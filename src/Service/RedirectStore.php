<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\Filesystem\Filesystem;

/**
 * v0.10. Leaves a 301 from a page's old address to its new one, through the site's own mechanism when it has one.
 *
 * - "url_rewrite": terminal42/contao-url-rewrite (doublespark.co.uk has 1.8.4). Detected at run time by schema: a tl_url_rewrite table with the
 *   columns requestPath, responseUri and responseCode. A rule is a row of that table. The other columns written (name, type 'basic', priority,
 *   inactive, requestHosts, requestRequirements, tstamp) are written only when the column exists and in its real type.
 *   INFERENCE, NOT CHECKED: those column names and meanings are from memory of the url-rewrite 1.x source, which is not on this machine.
 * - "atlas": the bundle's own table tl_atlas_redirect (created by contao:migrate from the bundle's DCA), answered by RedirectListener. A rule is off
 *   when its status_code is 0 (kept, not deleted, so the history stays readable); every rule this class writes is 301.
 *
 * Chains and loops, in either mechanism, before a rule old -> new is added:
 * 1. every active rule whose SOURCE is the new path (for this host or any host) is switched off, so the new address is never redirected away
 *    from (url_rewrite: inactive '1'; atlas: status_code 0);
 * 2. every other rule whose TARGET is the old path is pointed at the new path, so an older address answers straight to the new one (no chain).
 * Paths are compared as written with a leading slash, without it, and (url_rewrite responseUri only) as https/http absolute addresses on the host.
 *
 * url-rewrite builds Symfony routes from its rules and the router caches them, so after writing to tl_url_rewrite the router cache is cleared:
 * through url-rewrite's own container listener when a service for it is found (INFERENCE: its class name and its onRecordsModified() method are
 * from memory), else by deleting %kernel.cache_dir%/url_matching_routes.php and url_generating_routes.php (and their .meta files) through Symfony
 * Filesystem, which makes the router rebuild them on the next request. With PHP opcache set not to revalidate timestamps the old compiled file
 * could still be served until opcache is reset (inference, not checked on a server).
 */
class RedirectStore
{
    public const OWN_TABLE = 'tl_atlas_redirect';
    public const REWRITE_TABLE = 'tl_url_rewrite';
    public const ROUTER_CACHE_FILES = ['url_matching_routes.php', 'url_matching_routes.php.meta', 'url_generating_routes.php', 'url_generating_routes.php.meta'];

    private ?string $mechanism = null;

    public function __construct(
        private readonly Connection $db,
        private readonly string $cacheDir,
        private readonly ?object $rewriteListener = null,
    ) {
    }

    /** 'url_rewrite' when the site has terminal42/contao-url-rewrite's table, else 'atlas'. */
    public function mechanism(): string
    {
        if (null === $this->mechanism) {
            $columns = ColumnTypes::of($this->db, self::REWRITE_TABLE);
            $this->mechanism = null !== $columns && isset($columns['requestpath'], $columns['responseuri'], $columns['responsecode']) ? 'url_rewrite' : 'atlas';
        }

        return $this->mechanism;
    }

    /** Throws when the mechanism cannot take a rule (the own table before contao:migrate has run), so the caller refuses before writing anything. */
    public function assertReady(): void
    {
        if ('atlas' === $this->mechanism() && null === ColumnTypes::of($this->db, self::OWN_TABLE)) {
            throw new \RuntimeException('tl_atlas_redirect does not exist yet: run contao:migrate after installing bundle v0.10.');
        }
    }

    /**
     * Adds old -> new (both paths with a leading slash) for $host ('' for any host), after the loop and chain steps above.
     *
     * @return array{redirect: array{from:string,to:string,host:?string,status:int,mechanism:string,id:int}, collapsed: list<array{id:int,from:string,previous_to:string,to:string,mechanism:string}>, deactivated: list<array{id:int,from:string,to:string,mechanism:string}>}
     */
    public function add(string $from, string $to, string $host, int $pageId, int $now): array
    {
        return 'url_rewrite' === $this->mechanism() ? $this->addRewrite($from, $to, $host, $now) : $this->addOwn($from, $to, $host, $pageId, $now);
    }

    /**
     * Clears the router cache when rules were written to tl_url_rewrite. Null when the mechanism is the bundle's own (no router cache involved),
     * true when cleared, false when clearing failed (the rule is saved; the router picks it up when its cache is next rebuilt).
     */
    public function clearRouterCache(): ?bool
    {
        if ('url_rewrite' !== $this->mechanism()) {
            return null;
        }
        if (null !== $this->rewriteListener && method_exists($this->rewriteListener, 'onRecordsModified')) {
            try {
                $this->rewriteListener->onRecordsModified();

                return true;
            } catch (\Throwable) {
                // Fall back to deleting the files.
            }
        }
        try {
            $files = array_map(fn (string $f): string => rtrim($this->cacheDir, '/').'/'.$f, self::ROUTER_CACHE_FILES);
            (new Filesystem())->remove($files);
            // A server whose opcache does not revalidate timestamps would go on serving the old compiled routes, so reset it as url-rewrite itself does.
            if (\function_exists('opcache_reset')) {
                opcache_reset();
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function addOwn(string $from, string $to, string $host, int $pageId, int $now): array
    {
        $table = self::OWN_TABLE;
        $deactivated = [];
        foreach ($this->db->fetchAllAssociative("SELECT id, host, source_path, target_path FROM $table WHERE source_path IN (?, ?) AND status_code > 0 ORDER BY id", [$to, ltrim($to, '/')]) as $row) {
            if ($this->hostApplies((string) $row['host'], $host)) {
                $this->db->update($table, ['status_code' => 0, 'tstamp' => $now], ['id' => (int) $row['id']]);
                $deactivated[] = ['id' => (int) $row['id'], 'from' => (string) $row['source_path'], 'to' => (string) $row['target_path'], 'mechanism' => 'atlas'];
            }
        }
        $collapsed = [];
        foreach ($this->db->fetchAllAssociative("SELECT id, host, source_path, target_path FROM $table WHERE target_path IN (?, ?) AND status_code > 0 ORDER BY id", [$from, ltrim($from, '/')]) as $row) {
            if ($this->hostApplies((string) $row['host'], $host)) {
                $this->db->update($table, ['target_path' => $to, 'tstamp' => $now], ['id' => (int) $row['id']]);
                $collapsed[] = ['id' => (int) $row['id'], 'from' => (string) $row['source_path'], 'previous_to' => (string) $row['target_path'], 'to' => $to, 'mechanism' => 'atlas'];
            }
        }
        $this->db->insert($table, ['tstamp' => $now, 'host' => $host, 'source_path' => $from, 'target_path' => $to, 'status_code' => 301, 'page_id' => $pageId, 'created' => $now]);
        $id = (int) $this->db->lastInsertId();

        return ['redirect' => ['from' => $from, 'to' => $to, 'host' => '' === $host ? null : $host, 'status' => 301, 'mechanism' => 'atlas', 'id' => $id], 'collapsed' => $collapsed, 'deactivated' => $deactivated];
    }

    private function addRewrite(string $from, string $to, string $host, int $now): array
    {
        $table = self::REWRITE_TABLE;
        $columns = ColumnTypes::of($this->db, $table) ?? [];
        $has = static fn (string $c): bool => isset($columns[strtolower($c)]);
        $select = 'id, requestPath, responseUri'.($has('requestHosts') ? ', requestHosts' : '').($has('inactive') ? ', inactive' : '');
        $active = fn (array $row): bool => !$has('inactive') || !ColumnTypes::isOn($row['inactive'] ?? '');
        $tstamp = $has('tstamp') ? ['tstamp' => $now] : [];

        $deactivated = [];
        if ($has('inactive')) {
            foreach ($this->db->fetchAllAssociative("SELECT $select FROM $table WHERE requestPath IN (?, ?) ORDER BY id", [$to, ltrim($to, '/')]) as $row) {
                if ($active($row) && $this->rewriteHostApplies($row['requestHosts'] ?? null, $host)) {
                    $this->db->update($table, ['inactive' => ColumnTypes::flag($columns['inactive'], true)] + $tstamp, ['id' => (int) $row['id']]);
                    $deactivated[] = ['id' => (int) $row['id'], 'from' => (string) $row['requestPath'], 'to' => (string) $row['responseUri'], 'mechanism' => 'url_rewrite'];
                }
            }
        }
        $off = array_column($deactivated, 'id');

        $targets = [$from, ltrim($from, '/')];
        if ('' !== $host) {
            $targets[] = 'https://'.$host.$from;
            $targets[] = 'http://'.$host.$from;
        }
        $marks = implode(', ', array_fill(0, \count($targets), '?'));
        $collapsed = [];
        foreach ($this->db->fetchAllAssociative("SELECT $select FROM $table WHERE responseUri IN ($marks) ORDER BY id", $targets) as $row) {
            if (\in_array((int) $row['id'], $off, true) || !$active($row) || !$this->rewriteHostApplies($row['requestHosts'] ?? null, $host)) {
                continue;
            }
            $this->db->update($table, ['responseUri' => $to] + $tstamp, ['id' => (int) $row['id']]);
            $collapsed[] = ['id' => (int) $row['id'], 'from' => (string) $row['requestPath'], 'previous_to' => (string) $row['responseUri'], 'to' => $to, 'mechanism' => 'url_rewrite'];
        }

        $row = [
            'tstamp' => $now,
            'name' => "Atlas: $from -> $to",
            'type' => 'basic',
            'priority' => 0,
            'inactive' => false,
            'requestHosts' => serialize('' === $host ? [] : [$host]),
            'requestPath' => $from,
            'requestRequirements' => serialize([]),
            'responseCode' => 301,
            'responseUri' => $to,
        ];
        $insert = [];
        foreach ($row as $name => $value) {
            $column = $columns[strtolower($name)] ?? null;
            if (null === $column) {
                continue;
            }
            if (\is_bool($value)) {
                $value = ColumnTypes::flag($column, $value);
            } elseif (\is_int($value)) {
                $value = ColumnTypes::number($column, $value);
            }
            $insert[$column->getName()] = $value;
        }
        $this->db->insert($table, $insert);
        $id = (int) $this->db->lastInsertId();

        return ['redirect' => ['from' => $from, 'to' => $to, 'host' => '' === $host ? null : $host, 'status' => 301, 'mechanism' => 'url_rewrite', 'id' => $id], 'collapsed' => $collapsed, 'deactivated' => $deactivated];
    }

    /** An own-table rule for $ruleHost applies to a page on $host when either is "any host" or they are the same host. */
    private function hostApplies(string $ruleHost, string $host): bool
    {
        return '' === $ruleHost || '' === $host || strtolower($ruleHost) === strtolower($host);
    }

    /** A url-rewrite rule's requestHosts is a serialised list; an empty or unreadable list means any host. */
    private function rewriteHostApplies(mixed $hosts, string $host): bool
    {
        if ('' === $host || null === $hosts || '' === $hosts) {
            return true;
        }
        $list = @unserialize((string) $hosts, ['allowed_classes' => false]);
        if (!\is_array($list) || [] === array_filter($list, static fn ($h): bool => '' !== trim((string) $h))) {
            return true;
        }
        foreach ($list as $h) {
            if (strtolower(trim((string) $h)) === strtolower($host)) {
                return true;
            }
        }

        return false;
    }
}
