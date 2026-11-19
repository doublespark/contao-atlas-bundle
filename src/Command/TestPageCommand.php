<?php

declare(strict_types=1);

namespace Doublespark\ContaoAtlasBundle\Command;

use Doctrine\DBAL\Connection;
use Doublespark\ContaoAtlasBundle\Service\ColumnTypes;
use Doublespark\ContaoAtlasBundle\Service\PageMetaWriter;
use Doublespark\ContaoAtlasBundle\Service\RedirectStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * v0.10. The page Atlas's smoke test writes to: one unpublished page under the site's first root (type root, lowest sorting then id), titled
 * "Atlas write test" with the alias atlas-write-test, hidden from navigation, out of the sitemap and the search index, robots noindex,nofollow,
 * holding one published article with one text element. The page itself stays unpublished, so visitors never see it.
 *
 * `atlas:test-page create` prints only the page id on stdout (one line); if the page already exists (that title and that alias under the first
 * root) it creates nothing and prints the existing id; if a different page under that root already has the alias, it fails and says so.
 * `atlas:test-page remove` removes that page (only that one, found by title and alias, and only if it has no child pages) with its articles and
 * their elements, plus the redirects the smoke test left for it (the bundle's own rows for the page id; url-rewrite rows named "Atlas: ..." whose
 * paths contain atlas-write-test), and prints `removed <id>` or `none`. Everything else goes to stderr.
 *
 * Written through DBAL (the rows are new or being removed whole; no version history is wanted for a test page), each column only where the
 * table has it and in its real type. Console only, never a route.
 */
#[AsCommand(name: 'atlas:test-page', description: 'Create or remove the unpublished page the Atlas smoke test writes to')]
class TestPageCommand extends Command
{
    public const TITLE = 'Atlas write test';
    public const ALIAS = 'atlas-write-test';
    public const ARTICLE_ALIAS = 'atlas-write-test-article';
    public const TEXT = '<p>Atlas write test. Safe to remove.</p>';

    public function __construct(private readonly Connection $db, private readonly PageMetaWriter $pages, private readonly RedirectStore $redirects)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'create or remove');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $err = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $action = (string) $input->getArgument('action');
        if (!\in_array($action, ['create', 'remove'], true)) {
            $err->writeln('Use atlas:test-page create or atlas:test-page remove.');

            return 2;
        }

        try {
            $root = $this->db->fetchAssociative("SELECT id FROM tl_page WHERE type = 'root' ORDER BY sorting, id");
            if (false === $root) {
                $err->writeln('This site has no root page.');

                return Command::FAILURE;
            }
            $rootId = (int) $root['id'];
            [$page, $taken] = $this->find($rootId);

            return 'create' === $action ? $this->create($rootId, $page, $taken, $output, $err) : $this->remove($page, $output, $err);
        } catch (\Throwable $e) {
            $err->writeln('atlas:test-page '.$action.' failed: '.$e::class.': '.$e->getMessage());

            return Command::FAILURE;
        }
    }

    /** @return array{0: ?int, 1: ?int} [the test page's id, the id of a different page under the root that has the alias] */
    private function find(int $rootId): array
    {
        $page = null;
        $taken = null;
        foreach ($this->db->fetchAllAssociative('SELECT id, title FROM tl_page WHERE alias = ? ORDER BY id', [self::ALIAS]) as $row) {
            if ($this->pages->rootIdOf((int) $row['id']) !== $rootId) {
                continue;
            }
            if (self::TITLE === (string) $row['title']) {
                $page ??= (int) $row['id'];
            } else {
                $taken ??= (int) $row['id'];
            }
        }

        return [$page, $taken];
    }

    private function create(int $rootId, ?int $page, ?int $taken, OutputInterface $output, OutputInterface $err): int
    {
        if (null !== $page) {
            $err->writeln('The Atlas write test page already exists; nothing created.');
            $output->write($page."\n");

            return Command::SUCCESS;
        }
        if (null !== $taken) {
            $err->writeln('Page '.$taken.' under the first root already has the alias '.self::ALIAS.' and is not the Atlas write test page; nothing created.');

            return Command::FAILURE;
        }

        $now = time();
        $this->db->beginTransaction();
        try {
            $sorting = (int) $this->db->fetchOne('SELECT MAX(sorting) FROM tl_page WHERE pid = ?', [$rootId]) + 128;
            // sitemap: 'map_never' on 4.13; written only where the column exists (inference: Contao 5 may not have it and relies on robots).
            $pageId = $this->insert('tl_page', [
                'pid' => $rootId, 'sorting' => $sorting, 'tstamp' => $now, 'title' => self::TITLE, 'alias' => self::ALIAS, 'type' => 'regular',
                'published' => false, 'hide' => true, 'noSearch' => true, 'robots' => 'noindex,nofollow', 'sitemap' => 'map_never',
            ]);
            $articleId = $this->insert('tl_article', [
                'pid' => $pageId, 'sorting' => 128, 'tstamp' => $now, 'title' => self::TITLE, 'alias' => self::ARTICLE_ALIAS, 'inColumn' => 'main', 'published' => true,
            ]);
            $this->insert('tl_content', [
                'pid' => $articleId, 'ptable' => 'tl_article', 'sorting' => 128, 'tstamp' => $now, 'type' => 'text',
                'headline' => serialize(['unit' => 'h2', 'value' => self::TITLE]), 'text' => self::TEXT, 'invisible' => false,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $err->writeln('Created the Atlas write test page (unpublished) under root '.$rootId.'.');
        $output->write($pageId."\n");

        return Command::SUCCESS;
    }

    private function remove(?int $page, OutputInterface $output, OutputInterface $err): int
    {
        if (null === $page) {
            $err->writeln('No Atlas write test page under the first root.');
            $output->write("none\n");

            return Command::SUCCESS;
        }
        $children = (int) $this->db->fetchOne('SELECT COUNT(*) FROM tl_page WHERE pid = ?', [$page]);
        if ($children > 0) {
            $err->writeln('The Atlas write test page ('.$page.') has '.$children.' child page'.(1 === $children ? '' : 's').'; nothing removed.');

            return Command::FAILURE;
        }

        $rewriteRows = 0;
        $this->db->beginTransaction();
        try {
            $articles = array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM tl_article WHERE pid = ?', [$page]));
            if ([] !== $articles) {
                $marks = implode(', ', array_fill(0, \count($articles), '?'));
                $elements = array_map('intval', $this->db->fetchFirstColumn("SELECT id FROM tl_content WHERE pid IN ($marks) AND (ptable = 'tl_article' OR ptable = '' OR ptable IS NULL)", $articles));
                // Elements nested in an element group (Contao 5), level by level.
                for ($level = $elements, $depth = 0; [] !== $level && $depth < 10; ++$depth) {
                    $m = implode(', ', array_fill(0, \count($level), '?'));
                    $level = array_map('intval', $this->db->fetchFirstColumn("SELECT id FROM tl_content WHERE ptable = 'tl_content' AND pid IN ($m)", $level));
                    array_push($elements, ...$level);
                }
                foreach (array_chunk($elements, 200) as $chunk) {
                    $this->db->executeStatement('DELETE FROM tl_content WHERE id IN ('.implode(', ', array_fill(0, \count($chunk), '?')).')', $chunk);
                }
                $this->db->executeStatement("DELETE FROM tl_article WHERE id IN ($marks)", $articles);
            }
            $this->db->delete('tl_page', ['id' => $page]);

            if (null !== ColumnTypes::of($this->db, RedirectStore::OWN_TABLE)) {
                $this->db->delete(RedirectStore::OWN_TABLE, ['page_id' => $page]);
            }
            $rewrite = 'url_rewrite' === $this->redirects->mechanism() ? ColumnTypes::of($this->db, RedirectStore::REWRITE_TABLE) : null;
            if (null !== $rewrite && isset($rewrite['name'])) {
                $rewriteRows = $this->db->executeStatement(
                    'DELETE FROM '.RedirectStore::REWRITE_TABLE." WHERE name LIKE 'Atlas: %' AND (requestPath LIKE ? OR responseUri LIKE ?)",
                    ['%'.self::ALIAS.'%', '%'.self::ALIAS.'%'],
                );
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        if ($rewriteRows > 0) {
            $this->redirects->clearRouterCache();
        }

        $err->writeln('Removed the Atlas write test page with its articles and elements.');
        $output->write('removed '.$page."\n");

        return Command::SUCCESS;
    }

    /** Inserts the columns the table has, flags in the column's real type, and answers the new id. */
    private function insert(string $table, array $values): int
    {
        $columns = ColumnTypes::of($this->db, $table) ?? throw new \RuntimeException("$table does not exist.");
        foreach ($values as $name => $value) {
            $column = $columns[strtolower($name)] ?? null;
            if (null !== $column && \is_bool($value)) {
                $values[$name] = ColumnTypes::flag($column, $value);
            } elseif (null !== $column && \is_int($value)) {
                $values[$name] = ColumnTypes::number($column, $value);
            }
        }
        $this->db->insert($table, ColumnTypes::existing($values, $columns));

        return (int) $this->db->lastInsertId();
    }
}
