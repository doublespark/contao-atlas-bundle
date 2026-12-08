<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Service;

use Contao\ContentModel;
use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;

/**
 * v0.11. Reads and changes the FAQs of one page (GET and POST|PUT /atlas-api/pages/{id}/faqs), in the shape the site keeps them in. Nothing here
 * deletes: a FAQ is retired by unpublishing it (an element's `invisible`, a record's `published`), and every change has a Contao version.
 *
 * The shape is SUPPLIED BY ATLAS on every call (`config`, a per-site setting on the Atlas side), because a custom element type is the site's own and
 * this bundle cannot know it:
 *
 *   shape "elements"     the FAQs are content elements, one per FAQ, of ONE type, in the page's article(s). config: element_type (a type name, for
 *                        example "text" or a site's own), question_field and answer_field (tl_content columns, for example "headline" and "text"),
 *                        css_class (optional; a class token the FAQ elements carry, REQUIRED for the general "text" type so ordinary text blocks are
 *                        never taken for FAQs), article_id (optional; which article to write to when the FAQ elements sit in more than one).
 *                        A new FAQ is a COPY of the last existing FAQ element in that article with its question and answer replaced, so every other
 *                        column the site's element type has (an icon, a setting) keeps the value the site's own FAQs carry. It is placed straight
 *                        after the last existing FAQ element. With no existing FAQ element on the page there is nothing to copy and the write is
 *                        refused (422): the bundle will not guess a custom element's columns.
 *   shape "faq_module"   Contao's own FAQ module: records in tl_faq, in the category the page's FAQ module (tl_module type faqpage or faqlist, put
 *                        in one of the page's articles as a "module" element) reads. config: module_id (optional, to choose when the page has
 *                        several), category_id (optional, to choose when the module reads several; it must be one of them). The bundle does NOT
 *                        create categories, modules or wiring: a page with none is reported, not changed.
 *
 * Reads answer `problems` (a list of {code, message}) instead of failing, so the caller can say why a page cannot be published to. A write is refused
 * with 422 for the first problem. A category read by a FAQ module on another page, or by more than one module, is never written to (the records would
 * change those pages too): the problem names the other modules.
 *
 * Operations (1 to 100): create {question, answer, published}, publish {faq_id, published}, reorder {order: [faq ids]}. Shape first (400 naming the
 * index), then each against the page (404 not one of this page's FAQs, 422), then applied in order in one transaction. reorder gives the listed
 * records the sorting values they already hold, in the order asked, so it is a pure permutation and is put back by listing the earlier order.
 *
 * INFERENCE, NOT CHECKED against a live Contao (none here): that headline and question text are stored with &, < and > as entities (the way the
 * back end's headline input keeps them), that tl_faq has `question`, `answer`, `published`, `start`, `stop`, `sorting`, `alias` and `author` on 4.13 and
 * 5.x, that a "module" element keeps the module id in tl_content.module, and that tl_module keeps the FAQ categories serialised in faq_categories.
 */
class PageFaqEditor
{
    public const MAX_OPERATIONS = 100;
    public const MAX_TEXT_BYTES = 1000000;
    public const MAX_QUESTION = 250;
    public const MODULE_TYPES = ['faqpage', 'faqlist'];
    /** Columns the question and answer field may never be: the ones Contao or the bundle owns. */
    private const RESERVED = ['id', 'pid', 'ptable', 'sorting', 'tstamp', 'type', 'invisible', 'start', 'stop', 'cssid', 'groups', 'protected', 'guests', 'module', 'published'];
    /** Columns a copied element does not carry over. */
    private const NOT_COPIED = ['id', 'pid', 'ptable', 'sorting', 'tstamp', 'invisible', 'start', 'stop'];

    public function __construct(
        private readonly Connection $db,
        private readonly ContaoFramework $framework,
        private readonly ContaoVersions $versions,
        private readonly PageMetaWriter $pages,
        private readonly PageContentEditor $content,
        private readonly ?object $tagManager,
    ) {
    }

    /**
     * @param array<string, mixed> $config the shape, from the query string of a GET
     *
     * @return array<string, mixed>
     */
    public function read(int $pageId, array $config): array
    {
        $cfg = self::config($config);
        $ctx = $this->context($pageId, $cfg);

        return $this->answer($pageId, $cfg, $ctx);
    }

    /**
     * @param array<string, mixed> $body {config: {...}, operations: [...]}
     *
     * @return array<string, mixed>
     */
    public function apply(int $pageId, array $body): array
    {
        [$cfg, $operations] = self::validate($body);
        $ctx = $this->context($pageId, $cfg);
        if ([] !== $ctx['problems']) {
            throw new WriteRefused(422, $ctx['problems'][0]['message'], $ctx['problems'][0]['code']);
        }
        $ids = array_map(static fn (array $f): int => $f['id'], $ctx['faqs']);
        foreach ($operations as $i => $op) {
            $this->check($op, $i, $ids, $ctx);
        }

        $this->framework->initialize();
        $now = time();
        $results = [];
        $versions = [];
        $tags = ['contao.db.tl_page.'.$pageId];
        $this->db->beginTransaction();
        try {
            foreach ($operations as $op) {
                $live = $this->context($pageId, $cfg);
                $r = match ($op['op']) {
                    'create' => $this->create($cfg, $live, $op, $now),
                    'publish' => $this->publish($cfg, $live, $op, $now),
                    'reorder' => $this->reorder($cfg, $live, $op, $now),
                };
                $results[] = ['op' => $op['op'], 'faq_id' => $r['faq_id'], 'previous' => $r['previous'], 'now' => $r['now']];
                array_push($versions, ...$r['versions']);
                array_push($tags, ...$r['tags']);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $tags = array_values(array_unique($tags));
        $cleared = false;
        if (null !== $this->tagManager && method_exists($this->tagManager, 'invalidateTags')) {
            $this->tagManager->invalidateTags($tags);
            $cleared = true;
        }

        return ['page_id' => $pageId, 'results' => $results, 'versions' => $versions, 'cache_tags' => $tags, 'cache_cleared' => $cleared,
            'faqs' => $this->read($pageId, $cfg)];
    }

    // ---- shape and config checks ---------------------------------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $in
     *
     * @return array{shape:string,element_type:string,question_field:string,answer_field:string,css_class:string,article_id:?int,module_id:?int,category_id:?int}
     */
    public static function config(array $in): array
    {
        $bad = static fn (string $why, string $field): WriteRefused => new WriteRefused(400, "config: $why", $field);
        $shape = $in['shape'] ?? null;
        if (!\in_array($shape, ['elements', 'faq_module'], true)) {
            throw $bad('shape must be "elements" or "faq_module".', 'shape');
        }
        $name = static function (string $key, string $pattern, bool $required) use ($in, $bad): string {
            $v = $in[$key] ?? '';
            if (!\is_string($v) || ($required && '' === $v) || ('' !== $v && 1 !== preg_match($pattern, $v))) {
                throw $bad("$key is missing or not a valid name.", $key);
            }

            return $v;
        };
        $int = static function (string $key) use ($in, $bad): ?int {
            if (!isset($in[$key]) || '' === $in[$key]) {
                return null;
            }
            $v = \is_string($in[$key]) && ctype_digit($in[$key]) ? (int) $in[$key] : $in[$key];
            if (!\is_int($v) || $v < 1) {
                throw $bad("$key must be a positive whole number.", $key);
            }

            return $v;
        };
        $cfg = ['shape' => $shape, 'element_type' => '', 'question_field' => '', 'answer_field' => '', 'css_class' => '', 'article_id' => null, 'module_id' => null, 'category_id' => null];
        if ('elements' === $shape) {
            $cfg['element_type'] = $name('element_type', '/^[a-z][a-z0-9_]*$/', true);
            $cfg['question_field'] = $name('question_field', '/^[A-Za-z][A-Za-z0-9_]*$/', true);
            $cfg['answer_field'] = $name('answer_field', '/^[A-Za-z][A-Za-z0-9_]*$/', true);
            $cfg['css_class'] = $name('css_class', '/^[A-Za-z0-9_-]+$/', false);
            $cfg['article_id'] = $int('article_id');
            foreach (['question_field', 'answer_field'] as $f) {
                if (\in_array(strtolower($cfg[$f]), self::RESERVED, true)) {
                    throw $bad("$f cannot be {$cfg[$f]}: Contao owns that column.", $f);
                }
            }
            if ($cfg['question_field'] === $cfg['answer_field']) {
                throw $bad('question_field and answer_field must be different columns.', 'answer_field');
            }
            if ('text' === $cfg['element_type'] && '' === $cfg['css_class']) {
                throw $bad('the general "text" element needs css_class, the class the FAQ elements carry, so ordinary text blocks are never taken for FAQs.', 'css_class');
            }
        } else {
            $cfg['module_id'] = $int('module_id');
            $cfg['category_id'] = $int('category_id');
        }

        return $cfg;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    public static function validate(array $body): array
    {
        $cfg = self::config(\is_array($body['config'] ?? null) && !array_is_list($body['config']) ? $body['config'] : []);
        $ops = $body['operations'] ?? null;
        if (!\is_array($ops) || !array_is_list($ops) || [] === $ops || \count($ops) > self::MAX_OPERATIONS) {
            throw new WriteRefused(400, 'operations must be a list of 1 to '.self::MAX_OPERATIONS.' operations.');
        }
        $out = [];
        foreach ($ops as $i => $op) {
            $bad = static fn (string $why): WriteRefused => new WriteRefused(400, "operations[$i]: $why", null, $i);
            if (!\is_array($op) || ([] !== $op && array_is_list($op))) {
                throw $bad('must be an object.');
            }
            $kind = $op['op'] ?? null;
            if (!\in_array($kind, ['create', 'publish', 'reorder'], true)) {
                throw $bad('op must be one of create, publish, reorder.');
            }
            $one = ['op' => $kind];
            if ('create' === $kind) {
                foreach (['question', 'answer'] as $k) {
                    if (!\is_string($op[$k] ?? null) || '' === trim($op[$k])) {
                        throw $bad("$k must be a non-empty string.");
                    }
                    $one[$k] = $op[$k];
                }
                if (mb_strlen($one['question']) > self::MAX_QUESTION) {
                    throw $bad('question is longer than '.self::MAX_QUESTION.' characters.');
                }
                if (\strlen($one['answer']) > self::MAX_TEXT_BYTES) {
                    throw $bad('answer is longer than '.self::MAX_TEXT_BYTES.' bytes.');
                }
                if (!\is_bool($op['published'] ?? null)) {
                    throw $bad('published must be true or false.');
                }
                $one['published'] = $op['published'];
            } elseif ('publish' === $kind) {
                if (!\is_int($op['faq_id'] ?? null) || $op['faq_id'] < 1) {
                    throw $bad('faq_id must be a positive whole number.');
                }
                if (!\is_bool($op['published'] ?? null)) {
                    throw $bad('published must be true or false.');
                }
                $one['faq_id'] = $op['faq_id'];
                $one['published'] = $op['published'];
            } else {
                $order = $op['order'] ?? null;
                if (!\is_array($order) || !array_is_list($order) || \count($order) < 1 || \count($order) !== \count(array_unique($order))) {
                    throw $bad('order must be a list of different FAQ numbers.');
                }
                foreach ($order as $id) {
                    if (!\is_int($id) || $id < 1) {
                        throw $bad('order must hold positive whole numbers only.');
                    }
                }
                $one['order'] = $order;
            }
            $out[] = $one;
        }

        return [$cfg, $out];
    }

    /** @param list<int> $ids */
    private function check(array $op, int $i, array $ids, array $ctx): void
    {
        $named = 'publish' === $op['op'] ? [$op['faq_id']] : ('reorder' === $op['op'] ? $op['order'] : []);
        foreach ($named as $id) {
            if (!\in_array($id, $ids, true)) {
                throw new WriteRefused(404, "operations[$i]: FAQ $id is not one of this page's FAQs.", null, $i);
            }
        }
        if ('reorder' === $op['op']) {
            $containers = array_unique(array_map(fn (int $id): int => $this->faqById($ctx, $id)['container'], $op['order']));
            if (\count($containers) > 1) {
                throw new WriteRefused(422, "operations[$i]: those FAQs are not all in the same ".('elements' === $ctx['shape'] ? 'article' : 'category').'.', null, $i);
            }
        }
    }

    // ---- reading the page ----------------------------------------------------------------------------------------------------------------

    /**
     * The page's FAQs and what stops a write, from the database as it is now.
     *
     * @return array{shape:string,faqs:list<array<string,mixed>>,problems:list<array{code:string,message:string}>,container:?int,anchor:?array,module:?array,modules:list<array>,categories:list<int>}
     */
    private function context(int $pageId, array $cfg): array
    {
        $articles = $this->content->articles($pageId);
        $ctx = ['shape' => $cfg['shape'], 'faqs' => [], 'problems' => [], 'container' => null, 'anchor' => null, 'module' => null, 'modules' => [], 'categories' => []];

        return 'elements' === $cfg['shape'] ? $this->elementsContext($cfg, $articles, $ctx) : $this->moduleContext($pageId, $cfg, $articles, $ctx);
    }

    private function elementsContext(array $cfg, array $articles, array $ctx): array
    {
        $columns = ColumnTypes::of($this->db, 'tl_content') ?? [];
        foreach (['question_field', 'answer_field'] as $f) {
            if (!isset($columns[strtolower($cfg[$f])])) {
                $ctx['problems'][] = ['code' => $f, 'message' => "tl_content has no column {$cfg[$f]}, so this site's FAQ element cannot be read or written."];

                return $ctx;
            }
        }
        $perArticle = [];
        foreach ($articles as $a) {
            foreach ($this->content->elementRows((int) $a['id']) as $row) {
                if ($row['type'] !== $cfg['element_type']) {
                    continue;
                }
                $css = PageContentEditor::unserialized($row['cssID'] ?? null) ?? [];
                $classes = preg_split('/\s+/', trim((string) ($css[1] ?? ''))) ?: [];
                if ('' !== $cfg['css_class'] && !\in_array($cfg['css_class'], $classes, true)) {
                    continue;
                }
                $perArticle[(int) $a['id']][] = $row;
            }
        }
        $order = 0;
        foreach ($perArticle as $article => $rows) {
            foreach ($rows as $row) {
                $ctx['faqs'][] = $this->elementFaq($cfg, $row, $article, $order++);
            }
        }
        $want = $cfg['article_id'];
        if (null !== $want && !\in_array($want, array_map(static fn (array $a): int => (int) $a['id'], $articles), true)) {
            $ctx['problems'][] = ['code' => 'article_id', 'message' => "Article $want is not on this page."];

            return $ctx;
        }
        $holding = array_keys($perArticle);
        if (null === $want && [] === $holding) {
            $ctx['problems'][] = ['code' => 'no_existing_faq', 'message' => "This page has no existing {$cfg['element_type']} FAQ element to copy, so Atlas cannot tell where a new one goes or which columns it carries. Add one FAQ in the Contao back end first."];
        } elseif (null === $want && \count($holding) > 1) {
            $ctx['problems'][] = ['code' => 'ambiguous_article', 'message' => 'FAQ elements sit in more than one article (articles '.implode(', ', $holding).'), so Atlas does not guess which to write to.'];
        } else {
            $ctx['container'] = $want ?? $holding[0];
            $mine = $perArticle[$ctx['container']] ?? [];
            if ([] === $mine) {
                $ctx['problems'][] = ['code' => 'no_existing_faq', 'message' => "Article {$ctx['container']} has no existing FAQ element to copy."];
            } else {
                $ctx['anchor'] = end($mine);
            }
        }

        return $ctx;
    }

    private function moduleContext(int $pageId, array $cfg, array $articles, array $ctx): array
    {
        if (!class_exists(\Contao\FaqModel::class)) {
            $ctx['problems'][] = ['code' => 'faq_bundle_missing', 'message' => 'This site does not have Contao\'s FAQ bundle.'];

            return $ctx;
        }
        $found = [];
        foreach ($articles as $a) {
            foreach ($this->content->elementRows((int) $a['id']) as $row) {
                if ('module' === $row['type'] && (int) ($row['module'] ?? 0) > 0) {
                    $m = $this->db->fetchAssociative('SELECT * FROM tl_module WHERE id = ?', [(int) $row['module']]);
                    if (false !== $m && \in_array((string) $m['type'], self::MODULE_TYPES, true)) {
                        $found[(int) $m['id']] = $m;
                    }
                }
            }
        }
        $ctx['modules'] = array_values(array_map(fn (array $m): array => ['id' => (int) $m['id'], 'name' => (string) ($m['name'] ?? ''), 'type' => (string) $m['type'], 'categories' => $this->categoriesOf($m)], $found));
        $want = $cfg['module_id'];
        if (null !== $want && !isset($found[$want])) {
            $ctx['problems'][] = ['code' => 'module_not_on_page', 'message' => "FAQ module $want is not in any article of this page. If it comes from the page layout it shows on every page that uses the layout, so Atlas will not change its records."];

            return $ctx;
        }
        if (null === $want && [] === $found) {
            $ctx['problems'][] = ['code' => 'no_faq_module', 'message' => 'No FAQ module (faqpage or faqlist) is placed in an article of this page. Atlas does not create categories or modules: set one up in the Contao back end first.'];

            return $ctx;
        }
        if (null === $want && \count($found) > 1) {
            $ctx['problems'][] = ['code' => 'ambiguous_module', 'message' => 'This page has more than one FAQ module (modules '.implode(', ', array_keys($found)).'), so Atlas needs the one to use.'];

            return $ctx;
        }
        $module = $found[$want ?? array_key_first($found)];
        $ctx['module'] = ['id' => (int) $module['id'], 'name' => (string) ($module['name'] ?? ''), 'type' => (string) $module['type']];
        $categories = $this->categoriesOf($module);
        $ctx['categories'] = $categories;
        $category = $cfg['category_id'];
        if (null !== $category && !\in_array($category, $categories, true)) {
            $ctx['problems'][] = ['code' => 'category_not_read', 'message' => "FAQ module {$module['id']} does not read category $category."];

            return $ctx;
        }
        $category ??= 1 === \count($categories) ? $categories[0] : null;
        if (null === $category) {
            $ctx['problems'][] = ['code' => 'ambiguous_category', 'message' => [] === $categories ? "FAQ module {$module['id']} reads no category." : "FAQ module {$module['id']} reads several categories (".implode(', ', $categories).'), so Atlas needs the one to use.'];
        } else {
            $ctx['container'] = $category;
            $sharing = [];
            foreach ($this->db->fetchAllAssociative("SELECT * FROM tl_module WHERE id <> ? AND faq_categories IS NOT NULL AND faq_categories <> ''", [(int) $module['id']]) as $other) {
                if (\in_array($category, $this->categoriesOf($other), true)) {
                    $sharing[] = (int) $other['id'];
                }
            }
            $elsewhere = $this->db->fetchFirstColumn("SELECT DISTINCT a.pid FROM tl_content c JOIN tl_article a ON a.id = c.pid WHERE c.type = 'module' AND c.module = ? AND a.pid <> ?", [(int) $module['id'], $pageId]);
            if ([] !== $sharing || [] !== $elsewhere) {
                $ctx['problems'][] = ['code' => 'category_shared', 'message' => "Category $category is read by "
                    .([] !== $sharing ? 'other FAQ modules ('.implode(', ', $sharing).')' : '').([] !== $sharing && [] !== $elsewhere ? ' and ' : '')
                    .([] !== $elsewhere ? 'this module on other pages ('.implode(', ', array_map('intval', $elsewhere)).')' : '').', so changing its records would change those pages too. Nothing was changed.'];
            }
        }
        if ([] !== $categories) {
            $in = implode(',', array_map('intval', $categories));
            $order = 0;
            foreach ($this->db->fetchAllAssociative("SELECT * FROM tl_faq WHERE pid IN ($in) ORDER BY pid, sorting, id") as $row) {
                $ctx['faqs'][] = $this->recordFaq($row, $order++);
            }
        }

        return $ctx;
    }

    /** @return list<int> */
    private function categoriesOf(array $module): array
    {
        $list = PageContentEditor::unserialized($module['faq_categories'] ?? null) ?? [];

        return array_values(array_map('intval', array_filter($list, static fn ($v): bool => is_numeric($v) && (int) $v > 0)));
    }

    /** @return array<string, mixed> */
    private function elementFaq(array $cfg, array $row, int $article, int $order): array
    {
        $css = PageContentEditor::unserialized($row['cssID'] ?? null) ?? [];
        $question = $this->questionOut($cfg['question_field'], $row[$cfg['question_field']] ?? null);

        return ['id' => (int) $row['id'], 'container' => $article, 'article_id' => $article, 'position' => $order, 'sorting' => (int) $row['sorting'],
            'published' => !ColumnTypes::isOn($row['invisible'] ?? ''), 'live' => $this->live(!ColumnTypes::isOn($row['invisible'] ?? ''), $row),
            'question' => $question, 'answer' => (string) ($row[$cfg['answer_field']] ?? ''), 'css_id' => (string) ($css[0] ?? ''), 'css_class' => (string) ($css[1] ?? '')];
    }

    /** @return array<string, mixed> */
    private function recordFaq(array $row, int $order): array
    {
        $on = ColumnTypes::isOn($row['published'] ?? '');

        return ['id' => (int) $row['id'], 'container' => (int) $row['pid'], 'category_id' => (int) $row['pid'], 'position' => $order, 'sorting' => (int) $row['sorting'],
            'published' => $on, 'live' => $this->live($on, $row), 'question' => html_entity_decode((string) ($row['question'] ?? ''), ENT_QUOTES | ENT_HTML5),
            'answer' => (string) ($row['answer'] ?? ''), 'alias' => (string) ($row['alias'] ?? '')];
    }

    /** Published AND inside its start and stop times: what a visitor can actually see. */
    private function live(bool $published, array $row, ?int $now = null): bool
    {
        $now ??= time();
        $start = (int) ($row['start'] ?? 0);
        $stop = (int) ($row['stop'] ?? 0);

        return $published && ($start <= 0 || $start <= $now) && ($stop <= 0 || $stop > $now);
    }

    private function questionOut(string $field, mixed $stored): string
    {
        $text = 'headline' === strtolower($field) ? PageContentEditor::headlineOf($stored)['value'] : (string) ($stored ?? '');

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
    }

    private function answer(int $pageId, array $cfg, array $ctx): array
    {
        return ['page_id' => $pageId, 'url' => $this->pages->urlOf($pageId), 'shape' => $cfg['shape'], 'config' => $cfg, 'container' => $ctx['container'],
            'module' => $ctx['module'], 'categories' => $ctx['categories'], 'faqs' => array_map(static function (array $f): array {
                unset($f['container']);

                return $f;
            }, $ctx['faqs']), 'problems' => $ctx['problems']];
    }

    private function faqById(array $ctx, int $id): array
    {
        foreach ($ctx['faqs'] as $f) {
            if ($f['id'] === $id) {
                return $f;
            }
        }
        throw new \RuntimeException("No FAQ $id.");
    }

    // ---- the operations -------------------------------------------------------------------------------------------------------------------

    private function create(array $cfg, array $ctx, array $op, int $now): array
    {
        return 'elements' === $cfg['shape'] ? $this->createElement($cfg, $ctx, $op, $now) : $this->createRecord($cfg, $ctx, $op, $now);
    }

    private function createElement(array $cfg, array $ctx, array $op, int $now): array
    {
        $article = (int) $ctx['container'];
        $anchor = $ctx['anchor'];
        $columns = ColumnTypes::of($this->db, 'tl_content') ?? [];
        $values = [];
        foreach ($anchor as $name => $value) {
            if (!\in_array(strtolower((string) $name), self::NOT_COPIED, true)) {
                $values[$name] = $value;
            }
        }
        $css = PageContentEditor::unserialized($anchor['cssID'] ?? null) ?? [];
        $headline = 'headline' === strtolower($cfg['question_field']);
        $values[$cfg['question_field']] = $headline
            ? serialize(['unit' => PageContentEditor::headlineOf($anchor['headline'] ?? null)['unit'], 'value' => self::escape($op['question'])])
            : self::escape($op['question']);
        $values[$cfg['answer_field']] = $op['answer'];
        $values['cssID'] = serialize(['', (string) ($css[1] ?? '')]);
        $values['type'] = $cfg['element_type'];
        $values['pid'] = $article;
        $values['ptable'] = 'tl_article';
        $values['tstamp'] = $now;
        $values['sorting'] = (int) $anchor['sorting'] + 1;
        if (isset($columns['invisible'])) {
            $values['invisible'] = ColumnTypes::flag($columns['invisible'], !$op['published']);
        }
        if (isset($columns['start'])) {
            $values['start'] = '';
        }
        if (isset($columns['stop'])) {
            $values['stop'] = '';
        }
        if ($headline && mb_strlen((string) $values[$cfg['question_field']]) > 255) {
            throw new WriteRefused(422, 'The question is too long to store as a headline (Contao keeps it in 255 characters with its unit).');
        }
        $model = new ContentModel();
        foreach (ColumnTypes::existing($values, $columns) as $name => $value) {
            $model->$name = $value;
        }
        $model->save();
        $id = (int) $model->id;
        $others = array_values(array_filter(array_map(static fn (array $r): int => (int) $r['id'], $this->content->elementRows($article)), static fn (int $i): bool => $i !== $id));
        $at = array_search((int) $anchor['id'], $others, true);
        $this->content->renumber($article, $id, false === $at ? \count($others) : $at + 1);
        $versions = $this->versions->close($this->versions->open('tl_content', $id), 'tl_content', $id);

        return ['faq_id' => $id, 'previous' => null, 'now' => $this->faqNow($cfg, $id), 'versions' => [['table' => 'tl_content', 'id' => $id, 'version' => $versions]],
            'tags' => ['contao.db.tl_content.'.$id, 'contao.db.tl_article.'.$article]];
    }

    private function createRecord(array $cfg, array $ctx, array $op, int $now): array
    {
        $category = (int) $ctx['container'];
        $columns = ColumnTypes::of($this->db, 'tl_faq') ?? [];
        foreach (['question', 'answer', 'published', 'pid', 'sorting'] as $need) {
            if (!isset($columns[$need])) {
                throw new WriteRefused(422, "tl_faq has no $need column, so this site's FAQ records cannot be written.");
            }
        }
        $last = $this->db->fetchAssociative('SELECT * FROM tl_faq WHERE pid = ? ORDER BY sorting DESC, id DESC', [$category]);
        $values = [
            'pid' => $category,
            'sorting' => (false === $last ? 0 : (int) $last['sorting']) + 128,
            'tstamp' => $now,
            'question' => self::escape($op['question']),
            'answer' => $op['answer'],
            'published' => ColumnTypes::flag($columns['published'], $op['published']),
        ];
        if (isset($columns['alias'])) {
            $values['alias'] = $this->uniqueAlias($op['question']);
        }
        if (isset($columns['author']) && false !== $last && (int) ($last['author'] ?? 0) > 0) {
            $values['author'] = (int) $last['author'];
        }
        foreach (['start', 'stop'] as $window) {
            if (isset($columns[$window])) {
                $values[$window] = '';
            }
        }
        $model = new \Contao\FaqModel();
        foreach (ColumnTypes::existing($values, $columns) as $name => $value) {
            $model->$name = $value;
        }
        $model->save();
        $id = (int) $model->id;
        $versions = $this->versions->close($this->versions->open('tl_faq', $id), 'tl_faq', $id);

        return ['faq_id' => $id, 'previous' => null, 'now' => $this->faqNow($cfg, $id), 'versions' => [['table' => 'tl_faq', 'id' => $id, 'version' => $versions]],
            'tags' => ['contao.db.tl_faq.'.$id, 'contao.db.tl_faq_category.'.$category]];
    }

    private function publish(array $cfg, array $ctx, array $op, int $now): array
    {
        $id = $op['faq_id'];
        $previous = $this->faqById($ctx, $id);
        $elements = 'elements' === $cfg['shape'];
        $table = $elements ? 'tl_content' : 'tl_faq';
        $columns = ColumnTypes::of($this->db, $table) ?? [];
        $flag = $elements ? 'invisible' : 'published';
        if (!isset($columns[$flag])) {
            throw new WriteRefused(422, "$table has no $flag column, so a FAQ cannot be switched on or off.");
        }
        $opened = $this->versions->open($table, $id);
        $model = $this->model($elements ? ContentModel::class : \Contao\FaqModel::class, $id);
        $model->$flag = ColumnTypes::flag($columns[$flag], $elements ? !$op['published'] : $op['published']);
        $model->tstamp = $now;
        $model->save();
        $version = $this->versions->close($opened, $table, $id);

        return ['faq_id' => $id, 'previous' => $this->unscoped($previous), 'now' => $this->faqNow($cfg, $id), 'versions' => [['table' => $table, 'id' => $id, 'version' => $version]],
            'tags' => ['contao.db.'.$table.'.'.$id, $elements ? 'contao.db.tl_article.'.(int) $previous['container'] : 'contao.db.tl_faq_category.'.(int) $previous['container']]];
    }

    private function reorder(array $cfg, array $ctx, array $op, int $now): array
    {
        $elements = 'elements' === $cfg['shape'];
        $table = $elements ? 'tl_content' : 'tl_faq';
        $slots = array_map(fn (int $id): int => $this->faqById($ctx, $id)['sorting'], $op['order']);
        $current = $slots;
        sort($slots);
        $versions = [];
        $tags = [];
        foreach ($op['order'] as $n => $id) {
            if ($current[$n] === $slots[$n]) {
                continue;
            }
            $opened = $this->versions->open($table, $id);
            $model = $this->model($elements ? ContentModel::class : \Contao\FaqModel::class, $id);
            $model->sorting = $slots[$n];
            $model->tstamp = $now;
            $model->save();
            $versions[] = ['table' => $table, 'id' => $id, 'version' => $this->versions->close($opened, $table, $id)];
            $tags[] = 'contao.db.'.$table.'.'.$id;
        }
        $previous = array_map(static fn (array $f): int => $f['id'], $this->sortedBySorting($ctx, $op['order']));

        return ['faq_id' => $op['order'][0], 'previous' => ['order' => $previous], 'now' => ['order' => $op['order']], 'versions' => $versions, 'tags' => $tags];
    }

    /** @return list<array> */
    private function sortedBySorting(array $ctx, array $ids): array
    {
        $rows = array_map(fn (int $id): array => $this->faqById($ctx, $id), $ids);
        usort($rows, static fn (array $a, array $b): int => [$a['sorting'], $a['id']] <=> [$b['sorting'], $b['id']]);

        return $rows;
    }

    private function model(string $class, int $id): object
    {
        $model = $this->framework->getAdapter($class)->findByPk($id);
        if (null === $model) {
            throw new \RuntimeException("Contao has no $class row $id.");
        }

        return $model;
    }

    /** The FAQ as the read shows it now, from the database. */
    private function faqNow(array $cfg, int $id): ?array
    {
        if ('elements' === $cfg['shape']) {
            $row = $this->db->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', [$id]);

            return false === $row ? null : $this->unscoped($this->elementFaq($cfg, $row, (int) $row['pid'], 0));
        }
        $row = $this->db->fetchAssociative('SELECT * FROM tl_faq WHERE id = ?', [$id]);

        return false === $row ? null : $this->unscoped($this->recordFaq($row, 0));
    }

    private function unscoped(array $f): array
    {
        unset($f['container'], $f['position']);

        return $f;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars(trim($text), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function uniqueAlias(string $question): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($question)), '-');
        $slug = '' === $slug ? 'faq' : substr($slug, 0, 80);
        $alias = $slug;
        for ($n = 2; (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_faq WHERE alias = ?', [$alias]) > 0; ++$n) {
            $alias = $slug.'-'.$n;
        }

        return $alias;
    }
}
