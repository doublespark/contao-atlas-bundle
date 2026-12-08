<?php
// v0.11. Drives the bundle's real PagesController and PageFaqEditor (with PageContentEditor, PageMetaWriter, ContaoVersions) against SQLite in the Contao 5.x
// shape (boolean flags) and the 4.13 shape (char(1) flags), for the four FAQ shapes Atlas publishes to:
//   a  "text" elements marked by a css class (SJH-All Plant: div.ce_text.faq-question, an h2 and .rte)
//   b  Contao's FAQ module over tl_faq records (Fastrax, Relocation Monaco: .mod_faqpage, one section per record)
//   c  a site's own element type with an extra column of its own (Urban Square: div.ce_faq_box, header and body)
//   d  a site's own element type with its own question and answer columns (Artificial Grass Maintenance: div.ce_faq, .faq-item)
// Contao itself (framework, models, Versions) is the stand-in in tests/standins.php, so this proves the bundle's PHP logic and not Contao's: the real model save,
// Versions and the column names of a site's own element type are proved on a site. The element types and columns used for c and d are INVENTED for this test (the
// real ones are per-site settings supplied by Atlas and were not read from the sites).
//
// Run: php tests/pages_faq_sqlite.php

declare(strict_types=1);

namespace {
    require __DIR__.'/standins.php';
}

namespace {
    use Doublespark\ContaoAtlasBundle\Controller\PagesController;
    use Doublespark\ContaoAtlasBundle\Service\ContaoVersions;
    use Doublespark\ContaoAtlasBundle\Service\ImageInventory;
    use Doublespark\ContaoAtlasBundle\Service\PageContentEditor;
    use Doublespark\ContaoAtlasBundle\Service\PageFaqEditor;
    use Doublespark\ContaoAtlasBundle\Service\PageMetaWriter;
    use Doublespark\ContaoAtlasBundle\Service\RedirectStore;
    use Symfony\Component\HttpFoundation\Request;

    final class TestLog { public static array $calls = []; }
    final class TestAdapter
    {
        public function __construct(private string $class) {}
        public function __call(string $method, array $args): mixed { return ($this->class)::$method(...$args); }
    }
    final class TagManager { public array $tags = []; public function invalidateTags(array $tags): void { array_push($this->tags, ...$tags); } }

    $fails = 0;
    $passes = 0;
    function check(string $what, bool $ok, $detail = ''): void { global $fails, $passes; echo ($ok ? 'PASS ' : 'FAIL ').$what.($ok ? '' : '  '.json_encode($detail))."\n"; if ($ok) { ++$passes; } else { ++$fails; } }

    $SHAPES = [
        'a' => ['shape' => 'elements', 'element_type' => 'text', 'question_field' => 'headline', 'answer_field' => 'text', 'css_class' => 'faq-question'],
        'b' => ['shape' => 'faq_module'],
        'c' => ['shape' => 'elements', 'element_type' => 'faq_box', 'question_field' => 'headline', 'answer_field' => 'text'],
        'd' => ['shape' => 'elements', 'element_type' => 'faq', 'question_field' => 'faq_question', 'answer_field' => 'faq_answer'],
    ];

    /** One site with page 15 holding the FAQ shape asked for ($flags '5' or '413'). Pages 17 (no FAQs) and 18 (a shared category) are the refusal cases. */
    function site(string $flags): object
    {
        $db = STANDIN_DBAL ? new \Doctrine\DBAL\Connection() : \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $flag = '5' === $flags ? 'boolean NOT NULL default 0' : "char(1) NOT NULL default ''";
        $db->executeStatement("CREATE TABLE tl_page (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, sorting int NOT NULL default 0, tstamp int NOT NULL default 0,
            title varchar(255) NOT NULL default '', alias varchar(255) NOT NULL default '', type varchar(32) NOT NULL default 'regular', dns varchar(255) NOT NULL default '',
            urlPrefix varchar(128) NOT NULL default '', urlSuffix varchar(16) NOT NULL default '.html', pageTitle varchar(255) NOT NULL default '', description text NULL,
            published $flag, hide $flag, noSearch $flag, robots varchar(32) NOT NULL default '')");
        $db->executeStatement("CREATE TABLE tl_article (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, sorting int NOT NULL default 0, tstamp int NOT NULL default 0,
            title varchar(255) NOT NULL default '', alias varchar(255) NOT NULL default '', inColumn varchar(32) NOT NULL default 'main', published $flag)");
        $db->executeStatement("CREATE TABLE tl_content (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, ptable varchar(64) NOT NULL default '', sorting int NOT NULL default 0,
            tstamp int NOT NULL default 0, type varchar(64) NOT NULL default 'text', headline varchar(255) NOT NULL default 'a:2:{s:5:\"value\";s:0:\"\";s:4:\"unit\";s:2:\"h2\";}',
            text text NULL, cssID varchar(255) NOT NULL default '', invisible $flag, start varchar(10) NOT NULL default '', stop varchar(10) NOT NULL default '',
            module int NOT NULL default 0, faq_icon varchar(64) NOT NULL default '', faq_question varchar(255) NOT NULL default '', faq_answer text NULL)");
        $db->executeStatement("CREATE TABLE tl_module (id INTEGER PRIMARY KEY AUTOINCREMENT, name varchar(64) NOT NULL default '', type varchar(32) NOT NULL default '', faq_categories blob NULL)");
        $db->executeStatement("CREATE TABLE tl_faq_category (id INTEGER PRIMARY KEY AUTOINCREMENT, title varchar(255) NOT NULL default '')");
        $db->executeStatement("CREATE TABLE tl_faq (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, sorting int NOT NULL default 0, tstamp int NOT NULL default 0,
            question varchar(255) NOT NULL default '', alias varchar(255) NOT NULL default '', author int NOT NULL default 0, answer text NULL, published $flag,
            start varchar(10) NOT NULL default '', stop varchar(10) NOT NULL default '')");
        $db->executeStatement("CREATE TABLE tl_version (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, tstamp int NOT NULL default 0, version int NOT NULL default 1,
            fromTable varchar(255) NOT NULL default '', username varchar(64) NULL, data blob NULL)");
        $on = '5' === $flags ? 1 : '1';
        foreach ([[1, 0, 'root', 'root-1', 'www.example.com', 1], [15, 1, 'regular', 'faqs', '', 1], [17, 1, 'regular', 'empty', '', 2], [18, 1, 'regular', 'shared', '', 3]] as [$id, $pid, $type, $alias, $dns, $sorting]) {
            $db->insert('tl_page', ['id' => $id, 'pid' => $pid, 'type' => $type, 'alias' => $alias, 'dns' => $dns, 'sorting' => $sorting * 128, 'title' => 'Page '.$id, 'published' => $on]);
        }
        foreach ([[100, 15, 128], [101, 15, 256], [102, 17, 128], [103, 18, 128]] as [$id, $pid, $sorting]) {
            $db->insert('tl_article', ['id' => $id, 'pid' => $pid, 'sorting' => $sorting, 'title' => 'Art '.$id, 'alias' => 'art-'.$id, 'inColumn' => 'main', 'published' => $on]);
        }
        $h = static fn (string $v, string $u = 'h2'): string => serialize(['value' => $v, 'unit' => $u]);
        $css = static fn (string $class): string => serialize(['', $class]);
        $el = static function (int $id, int $pid, int $sorting, string $type, array $more = []) use ($db, $h): void {
            $db->insert('tl_content', array_merge(['id' => $id, 'pid' => $pid, 'ptable' => 'tl_article', 'sorting' => $sorting, 'type' => $type, 'headline' => $h(''), 'text' => null], $more));
        };
        // a: ordinary text blocks either side of two text FAQ elements, and a text block with another class.
        $el(2000, 100, 128, 'text', ['headline' => $h('Intro'), 'text' => '<p>Intro copy</p>']);
        $el(2001, 100, 256, 'text', ['headline' => $h('Old one?'), 'text' => '<p>Old a1</p>', 'cssID' => $css('faq-question extra')]);
        $el(2002, 100, 384, 'text', ['headline' => $h('Old two?'), 'text' => '<p>Old a2</p>', 'cssID' => $css('faq-question')]);
        $el(2003, 100, 512, 'text', ['headline' => $h('Outro'), 'text' => '<p>Outro copy</p>', 'cssID' => $css('other')]);
        // c: the site's own box element, with a column of its own that a new FAQ must carry too.
        $el(2010, 101, 128, 'faq_box', ['headline' => $h('Box old one?', 'h3'), 'text' => '<p>Box a1</p>', 'faq_icon' => 'star', 'cssID' => $css('box')]);
        $el(2011, 101, 256, 'faq_box', ['headline' => $h('Box old two?', 'h3'), 'text' => '<p>Box a2</p>', 'faq_icon' => 'star', 'cssID' => $css('box')]);
        $el(2012, 101, 384, 'text', ['headline' => $h('After boxes'), 'text' => '<p>x</p>']);
        // d: another own element type with its own columns.
        $el(2020, 101, 512, 'faq', ['faq_question' => 'Item old one?', 'faq_answer' => '<p>Item a1</p>', 'cssID' => $css('faq-item')]);
        $el(2021, 101, 640, 'faq', ['faq_question' => 'Item old two?', 'faq_answer' => '<p>Item a2</p>', 'cssID' => $css('faq-item')]);
        // b: a FAQ module in article 100 reading category 3 (strings, as Contao serialises the checkbox list), records in 3 and one in 4.
        $db->insert('tl_module', ['id' => 5, 'name' => 'Page FAQs', 'type' => 'faqpage', 'faq_categories' => serialize(['3'])]);
        $db->insert('tl_module', ['id' => 6, 'name' => 'Shared FAQs', 'type' => 'faqpage', 'faq_categories' => serialize(['9'])]);
        $db->insert('tl_module', ['id' => 7, 'name' => 'Not a FAQ module', 'type' => 'html', 'faq_categories' => null]);
        $el(2030, 100, 640, 'module', ['module' => 5]);
        $el(2031, 103, 128, 'module', ['module' => 6]);
        $el(2032, 102, 128, 'module', ['module' => 7]);
        $db->insert('tl_faq_category', ['id' => 3, 'title' => 'Page']);
        $db->insert('tl_faq_category', ['id' => 4, 'title' => 'Elsewhere']);
        foreach ([[1, 3, 128, 'Rec old one?', '<p>Rec a1</p>', 2], [2, 3, 256, 'Rec old two?', '<p>Rec a2</p>', 2], [3, 4, 128, 'Elsewhere?', '<p>No</p>', 0]] as [$id, $pid, $sorting, $q, $a, $author]) {
            $db->insert('tl_faq', ['id' => $id, 'pid' => $pid, 'sorting' => $sorting, 'question' => $q, 'alias' => 'rec-'.$id, 'answer' => $a, 'author' => $author, 'published' => $on]);
        }

        \Contao\Model::$db = $db;
        \Contao\Versions::$failOn = null;
        TestLog::$calls = [];
        $cacheDir = sys_get_temp_dir().'/atlas-pages-faq-'.bin2hex(random_bytes(4));
        mkdir($cacheDir);
        $framework = new \Contao\CoreBundle\Framework\ContaoFramework();
        $tags = new TagManager();
        $versions = new ContaoVersions($framework, $db);
        $writer = new PageMetaWriter($db, $framework, $tags, $versions, new RedirectStore($db, $cacheDir, null));
        $content = new PageContentEditor($db, $framework, $versions, $writer, $tags);
        $faqs = new PageFaqEditor($db, $framework, $versions, $writer, $content, $tags);

        return (object) ['db' => $db, 'tags' => $tags, 'flags' => $flags, 'controller' => new PagesController($writer, hash('sha256', 'tok'), $content, $faqs)];
    }

    function call(object $s, string $method, string $path, ?array $body = null, string $action = '', string $token = 'tok'): array
    {
        $r = Request::create('http://localhost'.$path, $method, [], [], [], [], null === $body ? null : json_encode($body));
        if ('' !== $token) { $r->headers->set('Authorization', 'Bearer '.$token); }
        $s->tags->tags = [];
        \Contao\Model::$db = $s->db;
        preg_match('#^/atlas-api/pages/(\d+)#', $path, $m);
        $id = (int) ($m[1] ?? 0);
        $res = 'faqs' === $action ? $s->controller->faqs($r, $id) : $s->controller->faqsWrite($r, $id);
        return [$res->getStatusCode(), json_decode((string) $res->getContent(), true)];
    }
    function read(object $s, int $page, array $cfg, string $token = 'tok'): array { return call($s, 'GET', "/atlas-api/pages/$page/faqs?".http_build_query($cfg), null, 'faqs', $token); }
    function write(object $s, int $page, array $cfg, array $ops, string $token = 'tok'): array { return call($s, 'POST', "/atlas-api/pages/$page/faqs", ['config' => $cfg, 'operations' => $ops], 'faqsWrite', $token); }
    function snapshot(object $s): string
    {
        $out = '';
        foreach (['tl_content', 'tl_faq', 'tl_version'] as $t) { $out .= $t.json_encode($s->db->fetchAllAssociative("SELECT * FROM $t ORDER BY id")); }
        return $out;
    }
    /** The ids of the FAQs the read shows, in order, and which are published. */
    function ids(array $answer): array { return array_map(static fn (array $f): int => $f['id'], $answer['faqs']); }
    function pubs(array $answer): array { return array_map(static fn (array $f): bool => $f['published'], $answer['faqs']); }
    function elementOrder(object $s, int $article): array { return array_map('intval', $s->db->fetchFirstColumn('SELECT id FROM tl_content WHERE pid = ? ORDER BY sorting, id', [$article])); }

    foreach (['5', '413'] as $flags) {
        $tag = '5' === $flags ? '[5.x]' : '[4.13]';
        foreach ($SHAPES as $key => $cfg) {
            $s = site($flags);
            $label = "$tag shape $key";
            [$st, $a] = read($s, 15, $cfg);
            $oldIds = 'b' === $key ? [1, 2] : ['a' => [2001, 2002], 'c' => [2010, 2011], 'd' => [2020, 2021]][$key];
            check("$label: read lists exactly the page's FAQs in order (ordinary text blocks are not FAQs)", 200 === $st && ids($a) === $oldIds && [] === $a['problems'] && [true, true] === pubs($a), [$st, $a]);
            check("$label: read gives the question and answer as plain stored text and the id to print", str_contains((string) $a['faqs'][0]['question'], 'one?') && str_contains((string) $a['faqs'][0]['answer'], '<p>') && $a['faqs'][0]['live'] === true, $a['faqs'][0] ?? null);
            check("$label: read is bearer-token only", 401 === read($s, 15, $cfg, '')[0] && 401 === read($s, 15, $cfg, 'wrong')[0], null);

            // 1. create the new set, unpublished
            $before = snapshot($s);
            $q1 = 'What does it cost & how long?';
            [$st, $w] = write($s, 15, $cfg, [
                ['op' => 'create', 'question' => $q1, 'answer' => '<p>New <strong>one</strong></p>', 'published' => false],
                ['op' => 'create', 'question' => 'Is it <b>safe</b>?', 'answer' => '<p>New two</p>', 'published' => false],
            ]);
            $newIds = array_map(static fn (array $r): int => (int) $r['faq_id'], $w['results'] ?? []);
            check("$label: create answers 200 with two new ids and a version each", 200 === $st && 2 === count($newIds) && !array_intersect($newIds, $oldIds) && 2 === count($w['versions']) && $w['versions'][0]['version'] >= 1, [$st, $w]);
            $after = $w['faqs'] ?? ['faqs' => []];
            check("$label: new FAQs follow the old ones, unpublished, so the page shows no change yet", ids($after) === [...$oldIds, ...$newIds] && pubs($after) === [true, true, false, false], $after);
            check("$label: question and answer round-trip (entities escaped on the way in, decoded on the way out)", $after['faqs'][2]['question'] === $q1 && $after['faqs'][3]['question'] === 'Is it <b>safe</b>?' && $after['faqs'][2]['answer'] === '<p>New <strong>one</strong></p>', $after['faqs'][2] ?? null);
            check("$label: the cache is cleared for the page and the new records", true === $w['cache_cleared'] && in_array('contao.db.tl_page.15', $w['cache_tags'], true) && count(array_filter($w['cache_tags'], static fn (string $t): bool => str_starts_with($t, 'contao.db.tl_faq.') || str_starts_with($t, 'contao.db.tl_content.'))) >= 2, $w['cache_tags'] ?? null);
            check("$label: nothing was deleted and the old FAQs are untouched", 2 === count(array_filter(ids($after), static fn (int $i): bool => in_array($i, $oldIds, true))) && [true, true] === array_slice(pubs($after), 0, 2), null);
            if ('b' === $key) {
                $rows = $s->db->fetchAllAssociative('SELECT * FROM tl_faq WHERE id IN ('.implode(',', $newIds).') ORDER BY id');
                check("$label: records land in the module's category, after the last record, with a unique alias and the author carried", 3 === (int) $rows[0]['pid'] && 384 === (int) $rows[0]['sorting'] && 512 === (int) $rows[1]['sorting'] && 'what-does-it-cost-how-long' === $rows[0]['alias'] && 2 === (int) $rows[0]['author'] && 'is-it-b-safe-b' === $rows[1]['alias'], $rows);
            } else {
                $article = 'a' === $key ? 100 : 101;
                $order = elementOrder($s, $article);
                $lastOld = max($oldIds);
                $pos = array_search($lastOld, $order, true);
                check("$label: new elements sit straight after the last existing FAQ element, in set order", array_slice($order, $pos + 1, 2) === $newIds, $order);
                $sorts = array_map('intval', $s->db->fetchFirstColumn('SELECT sorting FROM tl_content WHERE pid = ? ORDER BY sorting, id', [$article]));
                check("$label: the article is renumbered in steps of 128 with no ties", $sorts === array_map(static fn (int $i): int => 128 * ($i + 1), array_keys($sorts)), $sorts);
                $row = $s->db->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', [$newIds[0]]);
                check("$label: a new element is a copy of its neighbour (type, class, own columns) with no css id", $row['type'] === $cfg['element_type'] && 'tl_article' === $row['ptable'] && ['', 'a' === $key ? 'faq-question' : ('c' === $key ? 'box' : 'faq-item')] === unserialize($row['cssID']) && ('c' !== $key || 'star' === $row['faq_icon']), $row);
                if ('d' !== $key) {
                    check("$label: the headline is stored as Contao's serialised pair, keeping the neighbour's heading level", ['unit' => 'c' === $key ? 'h3' : 'h2', 'value' => 'What does it cost &amp; how long?'] === unserialize($row['headline']), $row['headline']);
                } else {
                    check("$label: a plain question column holds the escaped text", 'What does it cost &amp; how long?' === $row['faq_question'] && '<p>New <strong>one</strong></p>' === $row['faq_answer'], $row);
                }
                check("$label: the new element is hidden (invisible) until switched on", $row['invisible'] == ('5' === $flags ? 1 : '1'), $row['invisible']);
            }

            // 2. the switch: new on and old off in ONE call
            [$st, $w] = write($s, 15, $cfg, [
                ['op' => 'publish', 'faq_id' => $newIds[0], 'published' => true], ['op' => 'publish', 'faq_id' => $newIds[1], 'published' => true],
                ['op' => 'publish', 'faq_id' => $oldIds[0], 'published' => false], ['op' => 'publish', 'faq_id' => $oldIds[1], 'published' => false],
            ]);
            $now = $w['faqs'] ?? ['faqs' => []];
            check("$label: the switch publishes the new set and retires the old in one call", 200 === $st && pubs($now) === [false, false, true, true] && [true, true] === array_slice(array_map(static fn (array $f): bool => $f['live'], $now['faqs']), 2, 2), [$st, $now]);
            check("$label: each result carries the previous and the new state", false === $w['results'][0]['previous']['published'] && true === $w['results'][0]['now']['published'] && true === $w['results'][2]['previous']['published'] && false === $w['results'][2]['now']['published'], $w['results'] ?? null);
            check("$label: no row was deleted by the switch", count(ids($now)) === 4, ids($now));

            // 3. revert: old back on, new off, in one call
            [$st, $w] = write($s, 15, $cfg, [
                ['op' => 'publish', 'faq_id' => $oldIds[0], 'published' => true], ['op' => 'publish', 'faq_id' => $oldIds[1], 'published' => true],
                ['op' => 'publish', 'faq_id' => $newIds[0], 'published' => false], ['op' => 'publish', 'faq_id' => $newIds[1], 'published' => false],
            ]);
            check("$label: revert puts the old FAQs back on and the new off, in the old order", 200 === $st && pubs($w['faqs']) === [true, true, false, false] && array_slice(ids($w['faqs']), 0, 2) === $oldIds, $w['faqs'] ?? null);

            // 4. reorder and put back
            $order0 = ids($w['faqs']);
            [$st, $w] = write($s, 15, $cfg, [['op' => 'reorder', 'order' => array_reverse($oldIds)]]);
            check("$label: reorder swaps the two FAQs' places and nothing else", 200 === $st && ids($w['faqs']) === [$oldIds[1], $oldIds[0], $newIds[0], $newIds[1]], ids($w['faqs'] ?? ['faqs' => []]));
            [$st, $w] = write($s, 15, $cfg, [['op' => 'reorder', 'order' => $oldIds]]);
            check("$label: listing the earlier order puts it back", 200 === $st && ids($w['faqs']) === $order0, ids($w['faqs'] ?? ['faqs' => []]));
            check("$label: Contao keeps a version of every row written", (int) $s->db->fetchOne("SELECT COUNT(DISTINCT pid) FROM tl_version WHERE fromTable = ?", ['b' === $key ? 'tl_faq' : 'tl_content']) >= 4, null);

            // 5. refusals leave nothing changed
            $snap = snapshot($s);
            [$st1] = write($s, 15, $cfg, [['op' => 'delete', 'faq_id' => $oldIds[0]]]);
            [$st2] = write($s, 15, $cfg, [['op' => 'publish', 'faq_id' => 999999, 'published' => false]]);
            [$st3] = write($s, 15, $cfg, [['op' => 'publish', 'faq_id' => $oldIds[0], 'published' => 'yes']]);
            [$st4] = write($s, 15, $cfg, [['op' => 'create', 'question' => '', 'answer' => 'x', 'published' => false]]);
            [$st5] = write($s, 15, $cfg, [['op' => 'create', 'question' => 'Fine?', 'answer' => 'x', 'published' => false], ['op' => 'publish', 'faq_id' => 999999, 'published' => true]]);
            [$st6] = write($s, 15, $cfg, [['op' => 'reorder', 'order' => [$oldIds[0], $oldIds[0]]]]);
            [$st7] = write($s, 15, $cfg, [['op' => 'publish', 'faq_id' => $oldIds[0], 'published' => false]], 'wrong');
            check("$label: malformed, unknown, doubled and unauthorised operations are refused (400, 404, 401) with nothing changed", [400, 404, 400, 400, 404, 400, 401] === [$st1, $st2, $st3, $st4, $st5, $st6, $st7] && $snap === snapshot($s), [$st1, $st2, $st3, $st4, $st5, $st6, $st7]);
            \Contao\Versions::$failOn = 'create';
            [$stv, $wv] = write($s, 15, $cfg, [['op' => 'create', 'question' => 'Rolled back?', 'answer' => 'x', 'published' => false]]);
            \Contao\Versions::$failOn = null;
            check("$label: a failing version step is a 500 naming the step and rolls the whole write back", 500 === $stv && 'versions' === ($wv['step'] ?? null) && $snap === snapshot($s), [$stv, $wv]);
            check("$label: an unknown page is 404", 404 === read($s, 999, $cfg)[0] && 404 === write($s, 999, $cfg, [['op' => 'reorder', 'order' => [1]]])[0], null);
        }

        // ---- cases that are about one shape -------------------------------------------------------------------------------------------------
        $s = site($flags);
        $tag = '5' === $flags ? '[5.x]' : '[4.13]';
        [$st, $a] = read($s, 15, ['shape' => 'elements', 'element_type' => 'text', 'question_field' => 'headline', 'answer_field' => 'text']);
        check("$tag the general text element is refused without a class that marks the FAQs", 400 === $st && 'css_class' === ($a['field'] ?? null), [$st, $a]);
        [$st, $a] = read($s, 15, ['shape' => 'elements', 'element_type' => 'faq', 'question_field' => 'id', 'answer_field' => 'faq_answer']);
        check("$tag a Contao-owned column cannot be the question field", 400 === $st, [$st, $a]);
        [$st, $a] = read($s, 15, ['shape' => 'elements', 'element_type' => 'faq', 'question_field' => 'nope', 'answer_field' => 'faq_answer']);
        check("$tag a column the site does not have is reported as a problem and a write is 422", 200 === $st && 'question_field' === ($a['problems'][0]['code'] ?? null) && 422 === write($s, 15, ['shape' => 'elements', 'element_type' => 'faq', 'question_field' => 'nope', 'answer_field' => 'faq_answer'], [['op' => 'create', 'question' => 'q', 'answer' => 'a', 'published' => false]])[0], [$st, $a]);
        check("$tag a bad shape is 400", 400 === read($s, 15, ['shape' => 'other'])[0], null);

        $snap = snapshot($s);
        $cD = ['shape' => 'elements', 'element_type' => 'faq', 'question_field' => 'faq_question', 'answer_field' => 'faq_answer'];
        [$st, $a] = read($s, 17, $cD);
        check("$tag a page with no existing FAQ element reports it, and a write is 422 (nothing is guessed)", 200 === $st && 'no_existing_faq' === ($a['problems'][0]['code'] ?? null) && 422 === write($s, 17, $cD, [['op' => 'create', 'question' => 'q', 'answer' => 'a', 'published' => false]])[0] && $snap === snapshot($s), [$st, $a]);
        // FAQ elements in two articles: ambiguous until the article is named.
        $s->db->insert('tl_content', ['pid' => 100, 'ptable' => 'tl_article', 'sorting' => 768, 'type' => 'faq', 'faq_question' => 'Other article?', 'faq_answer' => '<p>x</p>', 'cssID' => serialize(['', 'faq-item'])]);
        [$st, $a] = read($s, 15, $cD);
        check("$tag FAQ elements in two articles: the write is refused as ambiguous, naming the articles", 'ambiguous_article' === ($a['problems'][0]['code'] ?? null) && 422 === write($s, 15, $cD, [['op' => 'create', 'question' => 'q', 'answer' => 'a', 'published' => false]])[0], $a['problems'] ?? null);
        [$st, $w] = write($s, 15, $cD + ['article_id' => 100], [['op' => 'create', 'question' => 'Named article?', 'answer' => '<p>y</p>', 'published' => false]]);
        check("$tag naming the article lets the write go there", 200 === $st && 100 === (int) $s->db->fetchOne('SELECT pid FROM tl_content WHERE id = ?', [$w['results'][0]['faq_id'] ?? 0]), [$st, $w]);
        check("$tag an article that is not on the page is a problem", 'article_id' === (read($s, 15, $cD + ['article_id' => 102])[1]['problems'][0]['code'] ?? null), null);

        // The FAQ module cases.
        $cB = ['shape' => 'faq_module'];
        [$st, $a] = read($s, 17, $cB);
        check("$tag a page with no FAQ module reports no_faq_module (a module of another type is not one), and a write is 422", 'no_faq_module' === ($a['problems'][0]['code'] ?? null) && 422 === write($s, 17, $cB, [['op' => 'create', 'question' => 'q', 'answer' => 'a', 'published' => false]])[0], $a['problems'] ?? null);
        [$st, $a] = read($s, 15, $cB);
        check("$tag the module and its category are named, and the other category's record is not the page's", 5 === $a['module']['id'] && 3 === $a['container'] && [3] === $a['categories'] && [1, 2] === ids($a), $a);
        [$st, $a] = read($s, 15, $cB + ['module_id' => 6]);
        check("$tag a module that is not in the page's articles is refused (it could come from the layout)", 'module_not_on_page' === ($a['problems'][0]['code'] ?? null), $a['problems'] ?? null);
        [$st, $a] = read($s, 15, $cB + ['category_id' => 4]);
        check("$tag a category the module does not read is refused", 'category_not_read' === ($a['problems'][0]['code'] ?? null), $a['problems'] ?? null);
        // a second module in the same page reading the same category: shared, so no write.
        $s->db->insert('tl_module', ['id' => 8, 'name' => 'Also reads 3', 'type' => 'faqlist', 'faq_categories' => serialize(['3'])]);
        $snap = snapshot($s);
        [$st, $a] = read($s, 15, $cB);
        check("$tag a category another module reads is shared: reported, and a write is 422 with nothing changed", 'category_shared' === ($a['problems'][0]['code'] ?? null) && 422 === write($s, 15, $cB, [['op' => 'create', 'question' => 'q', 'answer' => 'a', 'published' => false]])[0] && $snap === snapshot($s), $a['problems'] ?? null);
        $s->db->executeStatement('DELETE FROM tl_module WHERE id = 8');
        // the same module on another page: shared too.
        $s->db->insert('tl_content', ['pid' => 103, 'ptable' => 'tl_article', 'sorting' => 256, 'type' => 'module', 'module' => 5]);
        check("$tag the same module placed on another page is shared too", 'category_shared' === (read($s, 15, $cB)[1]['problems'][0]['code'] ?? null), null);
        $s->db->executeStatement("DELETE FROM tl_content WHERE type = 'module' AND module = 5 AND pid = 103");
        // several categories: ambiguous until chosen.
        $s->db->update('tl_module', ['faq_categories' => serialize(['3', '4'])], ['id' => 5]);
        [$st, $a] = read($s, 15, $cB);
        check("$tag a module reading two categories is ambiguous until one is named, and all its records are listed", 'ambiguous_category' === ($a['problems'][0]['code'] ?? null) && [1, 2, 3] === ids($a), $a['problems'] ?? null);
        [$st, $w] = write($s, 15, $cB + ['category_id' => 4], [['op' => 'create', 'question' => 'In four?', 'answer' => '<p>z</p>', 'published' => true]]);
        check("$tag naming the category writes there", 200 === $st && 4 === (int) $s->db->fetchOne('SELECT pid FROM tl_faq WHERE id = ?', [$w['results'][0]['faq_id'] ?? 0]), [$st, $w]);
        [$st, $w] = write($s, 15, $cB + ['category_id' => 4], [['op' => 'reorder', 'order' => [1, 3]]]);
        check("$tag reorder across two categories is refused", 422 === $st, [$st, $w]);
        // a stop time in the past: published but not live.
        $s->db->update('tl_faq', ['stop' => '1000'], ['id' => 2]);
        [$st, $a] = read($s, 15, $cB + ['category_id' => 3]);
        $two = array_values(array_filter($a['faqs'], static fn (array $f): bool => 2 === $f['id']))[0];
        check("$tag a record past its stop time is published but not live, so Atlas can tell", true === $two['published'] && false === $two['live'], $two);
    }

    // The capability list and version Atlas checks before it offers Publish.
    check('bundle_version 0.11.0 advertises pages_faq_read and pages_faq_write', '0.11.0' === ImageInventory::BUNDLE_VERSION && [] === array_diff(['pages_faq_read', 'pages_faq_write'], ImageInventory::CAPABILITIES), ImageInventory::CAPABILITIES);
    check('the editor cannot delete: it has no delete operation and the models are never asked to delete', [] === array_filter(TestLog::$calls, static fn (array $c): bool => 'delete' === $c[0]), null);

    echo "\n".(0 === $fails ? "ALL PASSED ($passes)" : "$fails FAILED, $passes passed")."\n";
    exit(0 === $fails ? 0 : 1);
}
