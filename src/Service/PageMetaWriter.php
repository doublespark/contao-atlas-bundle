<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\PageModel;
use Doctrine\DBAL\Connection;

/**
 * v0.4: reads and writes a page's meta title (tl_page.pageTitle) and meta description (tl_page.description). Both column names are the same on
 * Contao 4.13 and 5.x (checked in the sources of 4.13.56 and 5.7 on 2 November 2026; not run against a live site). The write goes through
 * PageModel::save(), Contao's own model path, never raw SQL. Contao's model save does not empty the page cache, so after a save the page's
 * cache tag (contao.db.tl_page.<id>) is invalidated through the cache tag manager where the site has one, and the answer says whether that happened.
 *
 * v0.10: the same write also takes the page's alias (its address). A change of alias is checked first (malformed, already used under the same
 * site root, a root or folder page, the home page: 422, nothing saved), renames the pages below it whose alias starts with "<old alias>/", and
 * leaves a 301 from every old address to its new one through RedirectStore. Every row changed gets a Contao version first (ContaoVersions), and
 * the whole action is one database transaction: a refusal or a failed version step leaves nothing written. The router cache (url-rewrite rules)
 * and the page cache tags are cleared after the commit.
 */
class PageMetaWriter
{
    public const MAX_ALIAS = 255;

    public function __construct(
        private readonly Connection $db,
        private readonly ContaoFramework $framework,
        private readonly ?object $tagManager,
        private readonly ?ContaoVersions $versions = null,
        private readonly ?RedirectStore $redirects = null,
    ) {
    }

    /**
     * v0.8. The pages $url points at, resolved the way Contao routes a request: the URL's host picks the site root (a root whose dns is that host, then
     * its www or apex twin, then a root with an empty dns, which answers any host), the root's URL prefix (language) and URL suffix are taken off the
     * path, and what is left is the alias (an empty path is the home page, alias index). A page counts only under the root it belongs to, found by
     * walking up the page tree. More than one row means the address is still ambiguous inside the chosen root(s); the controller refuses those with 409.
     * A URL with no host (a bare path) is not filtered by host. Implemented here, not through Contao's page finder: it routes a live request and takes
     * no URL, and its API differs between 4.13 and 5.x (inference; Contao's source is not on the build machine).
     *
     * @return list<array{id:int,alias:string,type:string,pageTitle:string,description:string,url:?string}>
     */
    public function findByUrl(string $url): array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = rawurldecode(trim((string) parse_url($url, PHP_URL_PATH), '/'));

        $roots = $this->roots();

        // Which roots can answer this host: the best-ranked group only (an exact dns beats the www/apex twin beats an empty dns).
        $eligible = $roots;
        if ('' !== $host) {
            $ranked = [];
            foreach ($roots as $id => $root) {
                $rank = $this->hostRank($host, (string) ($root['dns'] ?? ''));
                if (null !== $rank) {
                    $ranked[$rank][$id] = $root;
                }
            }
            ksort($ranked);
            $eligible = [] === $ranked ? [] : reset($ranked);
        }

        $found = [];
        foreach ($eligible as $rootId => $root) {
            $alias = $this->aliasUnder($root, $path);
            if (null === $alias) {
                continue;
            }
            $aliases = '' === $alias ? ['index', '/'] : [$alias];
            $in = implode(', ', array_fill(0, \count($aliases), '?'));
            $rows = $this->db->fetchAllAssociative("SELECT id, pid, alias, type, pageTitle, description FROM tl_page WHERE alias IN ($in) AND type NOT IN ('root', 'folder') ORDER BY id", $aliases);
            foreach ($rows as $row) {
                if ($this->rootOf((int) $row['pid'], $roots) === $rootId) {
                    $found[(int) $row['id']] = $this->shape($row, $root);
                }
            }
        }
        ksort($found);

        return array_values($found);
    }

    /** 0 exact dns, 1 www/apex twin, 2 empty dns (answers any host), null when the root's dns is some other host. */
    private function hostRank(string $host, string $dns): ?int
    {
        $dns = strtolower(trim($dns));
        if ('' === $dns) {
            return 2;
        }
        $dns = (string) preg_replace('/:\d+$/', '', $dns);
        if ($dns === $host) {
            return 0;
        }
        $bare = static fn (string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;

        return $bare($dns) === $bare($host) ? 1 : null;
    }

    /** The alias this path means under the root: its URL prefix and URL suffix taken off. Null when the path cannot belong to this root. */
    private function aliasUnder(array $root, string $path): ?string
    {
        $prefix = trim((string) ($root['urlPrefix'] ?? ''), '/');
        if ('' !== $prefix) {
            if ($path === $prefix) {
                $path = '';
            } elseif (str_starts_with($path, $prefix.'/')) {
                $path = substr($path, \strlen($prefix) + 1);
            } else {
                return null;
            }
        }
        // The root's own suffix (a root with the column empty has none). Lenient: a path that lacks it still resolves, because the address was
        // handed over by a person; a site with no such column at all (very old Contao) gets the old .html/.htm strip.
        if (\array_key_exists('urlSuffix', $root)) {
            $suffix = (string) $root['urlSuffix'];
            if ('' !== $suffix && '/' !== $suffix && str_ends_with($path, $suffix)) {
                $path = substr($path, 0, -\strlen($suffix));
            }
        } else {
            $path = (string) preg_replace('/\.(html|htm)$/i', '', $path);
        }

        return trim($path, '/');
    }

    /** @param array<int,array> $roots */
    private function rootOf(int $pid, array $roots): ?int
    {
        for ($depth = 0; $depth < 50 && $pid > 0; ++$depth) {
            if (isset($roots[$pid])) {
                return $pid;
            }
            $up = $this->db->fetchOne('SELECT pid FROM tl_page WHERE id = ?', [$pid]);
            if (false === $up) {
                return null;
            }
            $pid = (int) $up;
        }

        return null;
    }

    /** v0.10. The id of the site root a page sits under (walking up pid), or null. Shared with the atlas:test-page command. */
    public function rootIdOf(int $pageId): ?int
    {
        $roots = $this->roots();

        return isset($roots[$pageId]) ? $pageId : $this->rootOf($pageId, $roots);
    }

    /** @return array<int, array<string, mixed>> every root page, by id */
    private function roots(): array
    {
        $roots = [];
        foreach ($this->db->fetchAllAssociative("SELECT * FROM tl_page WHERE type = 'root' ORDER BY id") as $root) {
            $roots[(int) $root['id']] = $root;
        }

        return $roots;
    }

    /** The root row a page belongs to (itself for a root page), or null for a page outside any root. */
    private function rootRow(array $page, array $roots): ?array
    {
        if ('root' === (string) $page['type']) {
            return $roots[(int) $page['id']] ?? null;
        }
        $rootId = $this->rootOf((int) $page['pid'], $roots);

        return null === $rootId ? null : $roots[$rootId];
    }

    /**
     * v0.10. The public path of an alias under a root: "/" + the root's URL prefix + the alias + the root's URL suffix; the home page (alias index)
     * is "/" (or "/<prefix>/"). A root with no urlSuffix column (an older shape) gets ".html", the old default. Null for an empty alias.
     * INFERENCE, NOT CHECKED: the same reading of Contao's routing as findByUrl (Contao's source is not on this machine).
     */
    public function pathFor(string $alias, ?array $root): ?string
    {
        $prefix = trim((string) ($root['urlPrefix'] ?? ''), '/');
        $base = '/'.('' === $prefix ? '' : $prefix.'/');
        if ('index' === $alias || '/' === $alias) {
            return $base;
        }
        if ('' === $alias) {
            return null;
        }
        $suffix = null !== $root && \array_key_exists('urlSuffix', $root) ? (string) $root['urlSuffix'] : '.html';

        return $base.$alias.$suffix;
    }

    /** The public address: https://<root dns><path> when the root has a dns, else the path. */
    public function urlFor(string $alias, ?array $root): ?string
    {
        $path = $this->pathFor($alias, $root);
        $dns = strtolower(trim((string) ($root['dns'] ?? '')));

        return null === $path || '' === $dns ? $path : 'https://'.$dns.$path;
    }

    /** v0.10. The public address of a page by id (null when there is no such page or it has no alias). */
    public function urlOf(int $id): ?string
    {
        $page = $this->db->fetchAssociative('SELECT id, pid, type, alias FROM tl_page WHERE id = ?', [$id]);
        if (false === $page) {
            return null;
        }

        return $this->urlFor((string) $page['alias'], $this->rootRow($page, $this->roots()));
    }

    /** @return array{id:int,alias:string,type:string,pageTitle:string,description:string,url:?string}|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT id, pid, alias, type, pageTitle, description FROM tl_page WHERE id = ?', [$id]);

        return false === $row ? null : $this->shape($row, $this->rootRow($row, $this->roots()));
    }

    /**
     * v0.10. Why $alias cannot be a page alias, or null when it can. Contao's own rule for a page alias (letters and digits in any script, "-", "_",
     * ".", and "/" between parts, never purely numeric) as remembered from its folderalias check (inference; Contao's source is not on this machine),
     * plus the forms that make a broken address: empty, spaces, a leading or trailing slash, "//", "." or ".." as a part, over 255 characters.
     */
    public static function aliasProblem(string $alias): ?string
    {
        if ('' === trim($alias)) {
            return 'alias is empty.';
        }
        if (1 === preg_match('/\s/u', $alias)) {
            return 'alias contains whitespace.';
        }
        if (str_starts_with($alias, '/') || str_ends_with($alias, '/')) {
            return 'alias must not start or end with a slash.';
        }
        if (str_contains($alias, '//')) {
            return 'alias must not contain an empty part (//).';
        }
        foreach (explode('/', $alias) as $part) {
            if ('.' === $part || '..' === $part) {
                return 'alias must not contain "." or ".." as a part.';
            }
        }
        if (is_numeric($alias) || 1 === preg_match('/^\pN+$/u', $alias)) {
            return 'alias must not be purely numeric (Contao refuses numeric aliases).';
        }
        if (mb_strlen($alias) > self::MAX_ALIAS) {
            return 'alias is longer than '.self::MAX_ALIAS.' characters.';
        }
        if (1 !== preg_match('/^[\pL\pN\/._-]+$/u', $alias)) {
            return 'alias may hold only letters, digits, "-", "_", "." and "/".';
        }

        return null;
    }

    /**
     * Saves the given fields and returns the page as it was before, the page as it is now, and what else the action did (see the class comment and
     * the v0.10 contract in the README).
     *
     * @param array{pageTitle?:string,description?:string,alias?:string} $fields
     *
     * @return array<string, mixed>
     */
    public function save(int $id, array $fields): array
    {
        $this->framework->initialize();
        $page = $this->db->fetchAssociative('SELECT * FROM tl_page WHERE id = ?', [$id]);
        if (false === $page) {
            throw new WriteRefused(404, 'Not found.');
        }
        $roots = $this->roots();
        $root = $this->rootRow($page, $roots);
        $rootId = null === $root ? null : (int) $root['id'];
        $oldAlias = (string) $page['alias'];
        $previousUrl = $this->urlFor($oldAlias, $root);

        /** @var array<int, array{0:string,1:string}> $renames id => [old alias, new alias], the page itself first */
        $renames = [];
        if (\array_key_exists('alias', $fields) && $fields['alias'] !== $oldAlias) {
            $renames = $this->plannedRenames($page, (string) $fields['alias'], $rootId, $roots);
            $this->redirects?->assertReady();
        }
        unset($fields['alias']);

        $now = time();
        $versions = [];
        $descendants = [];
        $redirects = [];
        $collapsed = [];
        $deactivated = [];
        $previous = ['pageTitle' => (string) $page['pageTitle'], 'description' => (string) $page['description'], 'alias' => $oldAlias, 'url' => $previousUrl];

        if ([] !== $fields || [] !== $renames) {
            $adapter = $this->framework->getAdapter(PageModel::class);
            $this->db->beginTransaction();
            try {
                $changes = $fields;
                if (isset($renames[$id])) {
                    $changes['alias'] = $renames[$id][1];
                }
                $versions[] = $this->savePage($adapter, $id, $changes, $now);

                foreach ($renames as $pageId => [$from, $to]) {
                    if ($pageId === $id) {
                        continue;
                    }
                    $versions[] = $this->savePage($adapter, $pageId, ['alias' => $to], $now);
                    $descendants[] = ['id' => $pageId, 'previous_alias' => $from, 'alias' => $to, 'previous_url' => $this->urlFor($from, $root), 'url' => $this->urlFor($to, $root)];
                }

                if (null !== $this->redirects) {
                    $host = strtolower(trim((string) ($root['dns'] ?? '')));
                    foreach ($renames as $pageId => [$from, $to]) {
                        $fromPath = $this->pathFor($from, $root);
                        $toPath = $this->pathFor($to, $root);
                        if (null === $fromPath || null === $toPath || $fromPath === $toPath) {
                            continue;
                        }
                        $added = $this->redirects->add($fromPath, $toPath, $host, $pageId, $now);
                        $redirects[] = $added['redirect'];
                        array_push($collapsed, ...$added['collapsed']);
                        array_push($deactivated, ...$added['deactivated']);
                    }
                }
                $this->db->commit();
            } catch (\Throwable $e) {
                if ($this->db->isTransactionActive()) {
                    $this->db->rollBack();
                }
                throw $e;
            }
        }

        $routerCache = [] !== $redirects && null !== $this->redirects ? $this->redirects->clearRouterCache() : null;
        $tags = [];
        if ([] !== $versions) {
            $tags[] = 'contao.db.tl_page.'.$id;
            foreach ($descendants as $d) {
                $tags[] = 'contao.db.tl_page.'.$d['id'];
            }
        }
        $now = $this->find($id) ?? [];

        return [
            'id' => $id,
            'pageTitle' => $now['pageTitle'] ?? '',
            'description' => $now['description'] ?? '',
            'alias' => $now['alias'] ?? '',
            'url' => $now['url'] ?? null,
            'previous' => $previous,
            'versions' => $versions,
            'descendants' => $descendants,
            'redirects' => $redirects,
            'redirects_collapsed' => array_map(static fn (array $c): array => ['id' => $c['id'], 'from' => $c['from'], 'previous_to' => $c['previous_to'], 'to' => $c['to'], 'mechanism' => $c['mechanism']], $collapsed),
            'redirects_deactivated' => $deactivated,
            'cache_tags' => $tags,
            'cache_cleared' => [] !== $tags && $this->invalidate($tags),
            'router_cache_cleared' => $routerCache,
        ];
    }

    /**
     * The renames an alias change means, checked: the page itself and every page below it whose alias starts with "<old alias>/". Refuses (422,
     * field alias) a root or folder page, the home page, a malformed alias, and an alias another page under the same site root already has.
     *
     * @param array<int, array> $roots
     *
     * @return array<int, array{0:string,1:string}>
     */
    private function plannedRenames(array $page, string $new, ?int $rootId, array $roots): array
    {
        $id = (int) $page['id'];
        $old = (string) $page['alias'];
        if (\in_array((string) $page['type'], ['root', 'folder'], true)) {
            throw new WriteRefused(422, 'A '.$page['type'].' page has no address of its own; its alias is not changed here.', 'alias');
        }
        if ('index' === $old || '/' === $old) {
            throw new WriteRefused(422, 'This is the home page (alias '.$old.'); its address is not changed here, because a redirect from the home page would take over the site\'s front door.', 'alias');
        }
        if (null !== $problem = self::aliasProblem($new)) {
            throw new WriteRefused(422, $problem, 'alias');
        }

        $renames = [$id => [$old, $new]];
        if ('' !== $old) {
            foreach ($this->descendantsOf($id) as $child) {
                $alias = (string) $child['alias'];
                if (str_starts_with($alias, $old.'/') && 'root' !== (string) $child['type']) {
                    $renamed = $new.'/'.substr($alias, \strlen($old) + 1);
                    if (null !== $problem = self::aliasProblem($renamed)) {
                        throw new WriteRefused(422, 'Page '.$child['id'].' below this one would become "'.$renamed.'": '.$problem, 'alias');
                    }
                    $renames[(int) $child['id']] = [$alias, $renamed];
                }
            }
        }

        foreach ($renames as $pageId => [, $alias]) {
            foreach ($this->db->fetchAllAssociative("SELECT id, pid FROM tl_page WHERE alias = ? AND type != 'root'", [$alias]) as $other) {
                if (isset($renames[(int) $other['id']])) {
                    continue; // its own alias is changing in this action
                }
                if ($this->rootOf((int) $other['pid'], $roots) === $rootId) {
                    $whose = $pageId === $id ? 'This alias' : 'The alias "'.$alias.'" (for page '.$pageId.' below this one)';
                    throw new WriteRefused(422, $whose.' is already used by page '.$other['id'].' in the same site.', 'alias');
                }
            }
        }

        return $renames;
    }

    /** @return list<array{id:int|string,alias:string,type:string}> every page below $id, breadth first */
    private function descendantsOf(int $id): array
    {
        $out = [];
        $level = [$id];
        for ($depth = 0; $depth < 50 && [] !== $level; ++$depth) {
            $marks = implode(', ', array_fill(0, \count($level), '?'));
            $rows = $this->db->fetchAllAssociative("SELECT id, alias, type FROM tl_page WHERE pid IN ($marks) ORDER BY sorting, id", $level);
            array_push($out, ...$rows);
            $level = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        }

        return $out;
    }

    /**
     * One page row through Contao's model, with its version taken before and after (ContaoVersions; without the service, as before v0.10, no version).
     *
     * @return array{table:string,id:int,version:int}
     */
    private function savePage(object $adapter, int $id, array $changes, int $now): array
    {
        $versions = $this->versions?->open('tl_page', $id);
        $model = $adapter->findByPk($id);
        if (null === $model) {
            throw new \RuntimeException('Contao has no page '.$id.'.');
        }
        foreach ($changes as $name => $value) {
            $model->$name = $value;
        }
        $model->tstamp = $now;
        $model->save();

        return null === $versions ? ['table' => 'tl_page', 'id' => $id, 'version' => 0] : ['table' => 'tl_page', 'id' => $id, 'version' => $this->versions->close($versions, 'tl_page', $id)];
    }

    /** @param list<string> $tags */
    private function invalidate(array $tags): bool
    {
        if (null === $this->tagManager || !method_exists($this->tagManager, 'invalidateTags')) {
            return false;
        }
        $this->tagManager->invalidateTags(array_values(array_unique($tags)));

        return true;
    }

    /** @return array{id:int,alias:string,type:string,pageTitle:string,description:string,url:?string} */
    private function shape(array $row, ?array $root): array
    {
        return ['id' => (int) $row['id'], 'alias' => (string) $row['alias'], 'type' => (string) $row['type'], 'pageTitle' => (string) $row['pageTitle'], 'description' => (string) $row['description'], 'url' => $this->urlFor((string) $row['alias'], $root)];
    }
}
