<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

use Contao\ContentModel;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;

/**
 * v0.10. Reads and changes the content elements of a page's articles (GET and POST|PUT /atlas-api/pages/{id}/content).
 *
 * Read: the page's articles (tl_article, pid = page) by sorting, each with its elements (tl_content with ptable 'tl_article', or an empty ptable on
 * very old rows, and pid = the article) by sorting. Elements nested inside an element group (Contao 5, ptable tl_content) are not listed and count
 * as "not on this page". position is the element's 0-based place in its article; writable is true for the text and headline types only.
 *
 * Write: a list of 1 to 20 operations (update, add, move, remove). Every operation's shape is checked before anything is written (400 naming the
 * index); then every operation is checked against the page as it stands (404 element or article not on this page, 422 a type that cannot be
 * changed this way, 400 text on a headline element); then they are applied in order in one transaction, each re-checked as it is applied (an
 * operation that refers to an element an earlier one removed is a 404 and everything is rolled back).
 *
 * Rows are written through Contao's ContentModel (findByPk, set, save; new ContentModel for add; delete() for remove) with a Contao version before
 * and after (ContaoVersions). Sorting follows Contao's steps of 128: after an add, move or remove the article's elements are renumbered 128, 256, ...
 * The renumbering of the OTHER elements is a plain sorting update through DBAL (bookkeeping, no version), as moving an element in the back end
 * does not version its neighbours either (inference from memory of Contao's DC_Table, not checked).
 *
 * headline is Contao's serialised {unit, value} (unit h1 to h6; a plain string means h2). css_id and css_class are the serialised cssID pair.
 * invisible is written by the column's real type (char(1) on 4.13, boolean on 5.x). The HTML in text is stored as sent: Contao's back-end input
 * filter does not run on a model save, so Atlas is trusted to send clean HTML (as with the news body).
 */
class PageContentEditor
{
    public const MAX_OPERATIONS = 20;
    public const MAX_TEXT_BYTES = 1000000;
    public const WRITABLE = ['text', 'headline'];
    public const UNITS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /** @var array<string, \Doctrine\DBAL\Schema\Column>|null */
    private ?array $contentColumns = null;

    public function __construct(
        private readonly Connection $db,
        private readonly ContaoFramework $framework,
        private readonly ContaoVersions $versions,
        private readonly PageMetaWriter $pages,
        private readonly ?object $tagManager,
    ) {
    }

    /** @return array{page_id:int,url:?string,articles:list<array>} */
    public function read(int $pageId): array
    {
        $articles = [];
        foreach ($this->articles($pageId) as $article) {
            $elements = [];
            foreach ($this->elementRows((int) $article['id']) as $position => $row) {
                $elements[] = $this->shape($row, $position);
            }
            $articles[] = [
                'id' => (int) $article['id'],
                'title' => (string) ($article['title'] ?? ''),
                'alias' => (string) ($article['alias'] ?? ''),
                'inColumn' => (string) ($article['inColumn'] ?? ''),
                'sorting' => (int) ($article['sorting'] ?? 0),
                'published' => ColumnTypes::isOn($article['published'] ?? ''),
                'elements' => $elements,
            ];
        }

        return ['page_id' => $pageId, 'url' => $this->pages->urlOf($pageId), 'articles' => $articles];
    }

    /**
     * @param array<string, mixed> $body {operations: [...]}
     *
     * @return array<string, mixed>
     */
    public function apply(int $pageId, array $body): array
    {
        $operations = self::validate($body);
        $articleIds = array_map(static fn (array $a): int => (int) $a['id'], $this->articles($pageId));
        foreach ($operations as $index => $op) {
            $this->check($op, $index, $articleIds);
        }

        $this->framework->initialize();
        $adapter = $this->framework->getAdapter(ContentModel::class);
        $now = time();
        $results = [];
        $versions = [];
        $elements = [];
        $articles = [];

        $this->db->beginTransaction();
        try {
            foreach ($operations as $index => $op) {
                $row = $this->check($op, $index, $articleIds);
                $result = match ($op['op']) {
                    'update' => $this->update($adapter, $op, $row, $now),
                    'add' => $this->add($op, $now),
                    'move' => $this->move($adapter, $op, $row, $now),
                    'remove' => $this->remove($adapter, $row),
                };
                $results[] = ['op' => $op['op'], 'element_id' => $result['element_id'], 'previous' => $result['previous'], 'now' => $result['now']];
                $versions[] = $result['version'];
                $elements[] = $result['element_id'];
                array_push($articles, ...$result['articles']);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $tags = [];
        foreach (array_unique($elements) as $id) {
            $tags[] = 'contao.db.tl_content.'.$id;
        }
        foreach (array_unique($articles) as $id) {
            $tags[] = 'contao.db.tl_article.'.$id;
        }
        $tags[] = 'contao.db.tl_page.'.$pageId;
        $cleared = false;
        if (null !== $this->tagManager && method_exists($this->tagManager, 'invalidateTags')) {
            $this->tagManager->invalidateTags($tags);
            $cleared = true;
        }

        return ['page_id' => $pageId, 'results' => $results, 'versions' => $versions, 'cache_tags' => $tags, 'cache_cleared' => $cleared, 'content' => $this->read($pageId)];
    }

    /**
     * The shape check, before anything is read or written: 400 naming the index for anything malformed. Returns the operations normalised (headline as
     * {unit, value}).
     *
     * @return list<array<string, mixed>>
     */
    public static function validate(array $body): array
    {
        $ops = $body['operations'] ?? null;
        if (!\is_array($ops) || !array_is_list($ops) || [] === $ops || \count($ops) > self::MAX_OPERATIONS) {
            throw new WriteRefused(400, 'operations must be a list of 1 to '.self::MAX_OPERATIONS.' operations.');
        }
        $out = [];
        foreach ($ops as $i => $op) {
            $out[] = self::normalise($op, $i);
        }

        return $out;
    }

    private static function normalise(mixed $op, int $i): array
    {
        $bad = static fn (string $why): WriteRefused => new WriteRefused(400, "operations[$i]: $why", null, $i);
        if (!\is_array($op) || ([] !== $op && array_is_list($op))) {
            throw $bad('must be an object.');
        }
        $kind = $op['op'] ?? null;
        if (!\in_array($kind, ['update', 'add', 'move', 'remove'], true)) {
            throw $bad('op must be one of update, add, move, remove.');
        }
        $id = static function (string $key, bool $required) use ($op, $bad): ?int {
            if (!\array_key_exists($key, $op) && !$required) {
                return null;
            }
            $v = $op[$key] ?? null;
            if (!\is_int($v) || $v < 1) {
                throw $bad("$key must be a positive whole number.");
            }

            return $v;
        };
        $position = static function () use ($op, $bad): int {
            $v = $op['position'] ?? null;
            if (!\is_int($v) || $v < 0) {
                throw $bad('position must be a whole number, 0 or more.');
            }

            return $v;
        };
        $string = static function (string $key) use ($op, $bad): ?string {
            if (!\array_key_exists($key, $op)) {
                return null;
            }
            if (!\is_string($op[$key])) {
                throw $bad("$key must be a string.");
            }

            return $op[$key];
        };

        $out = ['op' => $kind];
        if ('add' === $kind) {
            $out['article_id'] = $id('article_id', true);
            $out['position'] = $position();
            $type = $op['type'] ?? null;
            if (!\in_array($type, self::WRITABLE, true)) {
                throw $bad('type must be "text" or "headline".');
            }
            $out['type'] = $type;
        } else {
            $out['element_id'] = $id('element_id', true);
        }
        if ('move' === $kind) {
            $out['position'] = $position();
            $out['article_id'] = $id('article_id', false);
        }

        if ('update' === $kind || 'add' === $kind) {
            if (\array_key_exists('headline', $op)) {
                $out['headline'] = self::headlineFrom($op['headline'], $bad);
            }
            if (null !== $text = $string('text')) {
                if (\strlen($text) > self::MAX_TEXT_BYTES) {
                    throw $bad('text is longer than '.self::MAX_TEXT_BYTES.' bytes.');
                }
                $out['text'] = $text;
            }
            if ('update' === $kind && !isset($out['headline']) && !isset($out['text'])) {
                throw $bad('update needs headline, text or both.');
            }
        }
        if ('add' === $kind) {
            if ('headline' === $out['type']) {
                if (isset($out['text'])) {
                    throw $bad('a headline element has no text; send headline only.');
                }
                if ('' === ($out['headline']['value'] ?? '')) {
                    throw $bad('a headline element needs a headline.');
                }
            } elseif (!isset($out['text'])) {
                throw $bad('a text element needs text.');
            }
            $cssId = $string('css_id') ?? '';
            $cssClass = trim($string('css_class') ?? '');
            if ('' !== $cssId && 1 !== preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $cssId)) {
                throw $bad('css_id must be empty or a CSS id (a letter, then letters, digits, "-" or "_").');
            }
            if (1 !== preg_match('/^[A-Za-z0-9_ -]*$/', $cssClass)) {
                throw $bad('css_class must be CSS class names separated by spaces.');
            }
            if (mb_strlen(serialize([$cssId, $cssClass])) > 255) {
                throw $bad('css_id and css_class together are too long to store.');
            }
            $out['css_id'] = $cssId;
            $out['css_class'] = $cssClass;
        }

        return $out;
    }

    /** @return array{unit:string,value:string} */
    private static function headlineFrom(mixed $value, \Closure $bad): array
    {
        if (\is_string($value)) {
            $headline = ['unit' => 'h2', 'value' => $value];
        } elseif (\is_array($value) && \is_string($value['value'] ?? null) && (!isset($value['unit']) || \in_array($value['unit'], self::UNITS, true))) {
            $headline = ['unit' => $value['unit'] ?? 'h2', 'value' => $value['value']];
        } else {
            throw $bad('headline must be a string or {unit: h1 to h6, value: string}.');
        }
        if (mb_strlen(serialize($headline)) > 255) {
            throw $bad('headline is too long to store (Contao keeps it in 255 characters with its unit).');
        }

        return $headline;
    }

    /**
     * The operation against the page as it stands: the element row it is about (null for add), or a refusal (404 not on this page, 422 a type that
     * cannot be changed this way, 400 text on a headline element).
     *
     * @param list<int> $articleIds
     */
    private function check(array $op, int $i, array $articleIds): ?array
    {
        $article = $op['article_id'] ?? null;
        if (null !== $article && !\in_array($article, $articleIds, true)) {
            throw new WriteRefused(404, "operations[$i]: article $article is not on this page.", null, $i);
        }
        if ('add' === $op['op']) {
            return null;
        }
        $row = $this->db->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', [$op['element_id']]);
        $ptable = false === $row ? null : (string) ($row['ptable'] ?? '');
        if (false === $row || !\in_array($ptable, ['', 'tl_article'], true) || !\in_array((int) $row['pid'], $articleIds, true)) {
            throw new WriteRefused(404, "operations[$i]: element {$op['element_id']} is not on this page.", null, $i);
        }
        $type = (string) $row['type'];
        if (\in_array($op['op'], ['update', 'remove'], true) && !\in_array($type, self::WRITABLE, true)) {
            throw new WriteRefused(422, "operations[$i]: element {$op['element_id']} is a $type element; only text and headline elements can be ".('update' === $op['op'] ? 'updated' : 'removed').' here.', null, $i);
        }
        if ('update' === $op['op'] && 'headline' === $type && isset($op['text'])) {
            throw new WriteRefused(400, "operations[$i]: element {$op['element_id']} is a headline element, which has no text; send headline only.", null, $i);
        }

        return $row;
    }

    private function update(object $adapter, array $op, array $row, int $now): array
    {
        $id = (int) $row['id'];
        $previous = $this->elementShape($id);
        $versions = $this->versions->open('tl_content', $id);
        $model = $this->model($adapter, $id);
        if (isset($op['headline'])) {
            $model->headline = serialize($op['headline']);
        }
        if (isset($op['text'])) {
            $model->text = $op['text'];
        }
        $model->tstamp = $now;
        $model->save();
        $version = $this->versions->close($versions, 'tl_content', $id);

        return ['element_id' => $id, 'previous' => $previous, 'now' => $this->elementShape($id), 'version' => $this->version($id, $version), 'articles' => [(int) $row['pid']]];
    }

    private function add(array $op, int $now): array
    {
        $article = (int) $op['article_id'];
        $siblings = \count($this->elementRows($article));
        $position = min($op['position'], $siblings);
        $columns = $this->contentColumns();
        $values = [
            'pid' => $article,
            'ptable' => 'tl_article',
            'sorting' => 128 * ($position + 1),
            'tstamp' => $now,
            'type' => $op['type'],
            'headline' => serialize($op['headline'] ?? ['unit' => 'h2', 'value' => '']),
            'cssID' => serialize([$op['css_id'], $op['css_class']]),
        ];
        if ('text' === $op['type']) {
            $values['text'] = $op['text'];
        }
        if (isset($columns['invisible'])) {
            $values['invisible'] = ColumnTypes::flag($columns['invisible'], false);
        }
        $model = new ContentModel();
        foreach (ColumnTypes::existing($values, $columns) as $name => $value) {
            $model->$name = $value;
        }
        $model->save();
        $id = (int) $model->id;
        $this->renumber($article, $id, $position);

        // A new row has no earlier state: initialize() stores this one as its first version, create() is then a no-op or the same state.
        $versions = $this->versions->open('tl_content', $id);
        $version = $this->versions->close($versions, 'tl_content', $id);

        return ['element_id' => $id, 'previous' => null, 'now' => $this->elementShape($id), 'version' => $this->version($id, $version), 'articles' => [$article]];
    }

    private function move(object $adapter, array $op, array $row, int $now): array
    {
        $id = (int) $row['id'];
        $from = (int) $row['pid'];
        $to = $op['article_id'] ?? $from;
        $previous = $this->elementShape($id);
        $versions = $this->versions->open('tl_content', $id);
        $others = array_values(array_filter($this->elementRows($to), static fn (array $r): bool => (int) $r['id'] !== $id));
        $position = min($op['position'], \count($others));
        $model = $this->model($adapter, $id);
        $model->pid = $to;
        $model->ptable = 'tl_article';
        $model->sorting = 128 * ($position + 1);
        $model->tstamp = $now;
        $model->save();
        $this->renumber($to, $id, $position);
        if ($to !== $from) {
            $this->renumber($from, null, 0);
        }
        $version = $this->versions->close($versions, 'tl_content', $id);

        return ['element_id' => $id, 'previous' => $previous, 'now' => $this->elementShape($id), 'version' => $this->version($id, $version), 'articles' => array_values(array_unique([$from, $to]))];
    }

    private function remove(object $adapter, array $row): array
    {
        $id = (int) $row['id'];
        $article = (int) $row['pid'];
        $previous = $this->elementShape($id);
        // initialize() before the delete keeps the element's history (its current state is stored if it had no version yet).
        $this->versions->open('tl_content', $id);
        $this->model($adapter, $id)->delete();
        $this->renumber($article, null, 0);

        return ['element_id' => $id, 'previous' => $previous, 'now' => null, 'version' => $this->version($id, $this->versions->latest('tl_content', $id)), 'articles' => [$article]];
    }

    /** Sets the article's elements to 128, 256, ... in their order, with $placed (when given) at $position. Only rows whose sorting differs are written. */
    private function renumber(int $article, ?int $placed, int $position): void
    {
        $ids = [];
        $sorting = [];
        foreach ($this->elementRows($article) as $row) {
            $sorting[(int) $row['id']] = (int) $row['sorting'];
            if ((int) $row['id'] !== $placed) {
                $ids[] = (int) $row['id'];
            }
        }
        if (null !== $placed) {
            array_splice($ids, min($position, \count($ids)), 0, [$placed]);
        }
        foreach ($ids as $n => $id) {
            $want = 128 * ($n + 1);
            if (($sorting[$id] ?? null) !== $want) {
                $this->db->update('tl_content', ['sorting' => $want], ['id' => $id]);
            }
        }
    }

    private function model(object $adapter, int $id): object
    {
        $model = $adapter->findByPk($id);
        if (null === $model) {
            throw new \RuntimeException('Contao has no content element '.$id.'.');
        }

        return $model;
    }

    /** @return array{table:string,id:int,version:int} */
    private function version(int $id, int $version): array
    {
        return ['table' => 'tl_content', 'id' => $id, 'version' => $version];
    }

    /** @return list<array<string, mixed>> */
    private function articles(int $pageId): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM tl_article WHERE pid = ? ORDER BY sorting, id', [$pageId]);
    }

    /** @return list<array<string, mixed>> the article's own elements (not those nested in an element group), in Contao's order */
    private function elementRows(int $articleId): array
    {
        return $this->db->fetchAllAssociative("SELECT * FROM tl_content WHERE pid = ? AND (ptable = 'tl_article' OR ptable = '' OR ptable IS NULL) ORDER BY sorting, id", [$articleId]);
    }

    /** The element as the read shows it, from the database as it is now; null when it no longer exists. */
    private function elementShape(int $id): ?array
    {
        $article = $this->db->fetchOne('SELECT pid FROM tl_content WHERE id = ?', [$id]);
        if (false === $article) {
            return null;
        }
        foreach ($this->elementRows((int) $article) as $position => $row) {
            if ((int) $row['id'] === $id) {
                return $this->shape($row, $position);
            }
        }

        return null;
    }

    private function shape(array $row, int $position): array
    {
        $css = self::unserialized($row['cssID'] ?? null);
        $type = (string) $row['type'];

        return [
            'id' => (int) $row['id'],
            'article_id' => (int) $row['pid'],
            'type' => $type,
            'headline' => self::headlineOf($row['headline'] ?? null),
            'text' => isset($row['text']) ? (string) $row['text'] : null,
            'css_id' => (string) ($css[0] ?? ''),
            'css_class' => (string) ($css[1] ?? ''),
            'invisible' => ColumnTypes::isOn($row['invisible'] ?? ''),
            'sorting' => (int) $row['sorting'],
            'position' => $position,
            'writable' => \in_array($type, self::WRITABLE, true),
        ];
    }

    /** @return array{unit:string,value:string} Contao's serialised headline; a plain (unserialised) string is an h2. */
    public static function headlineOf(mixed $stored): array
    {
        if (null === $stored || '' === $stored) {
            return ['unit' => 'h2', 'value' => ''];
        }
        $data = self::unserialized($stored);
        if (null === $data) {
            return ['unit' => 'h2', 'value' => (string) $stored];
        }
        $unit = (string) ($data['unit'] ?? '');

        return ['unit' => \in_array($unit, self::UNITS, true) ? $unit : 'h2', 'value' => (string) ($data['value'] ?? '')];
    }

    private static function unserialized(mixed $stored): ?array
    {
        if (!\is_string($stored) || !str_starts_with($stored, 'a:')) {
            return null;
        }
        $data = @unserialize($stored, ['allowed_classes' => false]);

        return \is_array($data) ? $data : null;
    }

    /** @return array<string, \Doctrine\DBAL\Schema\Column> */
    private function contentColumns(): array
    {
        return $this->contentColumns ??= ColumnTypes::of($this->db, 'tl_content') ?? [];
    }
}
