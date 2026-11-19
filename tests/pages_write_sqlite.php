<?php
// v0.10. Drives the bundle's real PagesController, PageMetaWriter, PageContentEditor, RedirectStore, RedirectListener, ContaoVersions and
// TestPageCommand against SQLite in two table shapes: Contao 5.x (flags are boolean columns, no tl_page.sitemap) and 4.13 (flags are char(1),
// tl_page.sitemap exists). Both redirect mechanisms: terminal42 url-rewrite's tl_url_rewrite (as remembered, see RedirectStore) and the bundle's own
// tl_atlas_redirect. Contao itself (the framework, PageModel, ContentModel, Controller::loadDataContainer, Versions) is a stand-in below, backed by
// the same SQLite tables, so this proves the bundle's PHP logic, not Contao's: the real model save, Versions, url-rewrite's columns and router cache,
// and the listener in a real kernel are proved on a site, not here.
//
// Libraries: BUNDLE_TEST_VENDOR (a composer vendor/ dir with doctrine/dbal and symfony/http-foundation; symfony/console, http-kernel and filesystem
// are used when present), else tests/lib/vendor. WHEN NO VENDOR IS FOUND the test falls back to minimal in-file stand-ins for the few DBAL,
// HttpFoundation, HttpKernel, Console and Filesystem methods the bundle calls (a PDO-backed Connection and so on), so it also runs on a machine with
// only PHP and pdo_sqlite. The stand-ins are declared only for classes the vendor does not provide.
//
// Run: php tests/pages_write_sqlite.php

declare(strict_types=1);

namespace {
    $V = getenv('BUNDLE_TEST_VENDOR') ?: __DIR__.'/lib/vendor';
    if (is_file("$V/autoload.php")) {
        require "$V/autoload.php";
    }
    spl_autoload_register(static function (string $c): void {
        $p = 'Doublespark\\ContaoAtlasBundle\\';
        if (str_starts_with($c, $p)) { $f = dirname(__DIR__).'/src/'.str_replace('\\', '/', substr($c, strlen($p))).'.php'; if (is_file($f)) { require $f; } }
    });
    define('STANDIN_DBAL', !class_exists(\Doctrine\DBAL\Connection::class));
    define('STANDIN_HTTP', !class_exists(\Symfony\Component\HttpFoundation\Request::class));
    define('STANDIN_KERNEL', !class_exists(\Symfony\Component\HttpKernel\Event\RequestEvent::class));
    define('STANDIN_CONSOLE', !class_exists(\Symfony\Component\Console\Command\Command::class));
    define('STANDIN_FS', !class_exists(\Symfony\Component\Filesystem\Filesystem::class));
}

// ---------------------------------------------------------------------------------------------------------------------------------------------
// Stand-ins for the libraries, only where the vendor does not provide them.
// ---------------------------------------------------------------------------------------------------------------------------------------------

namespace Doctrine\DBAL\Types {
    if (STANDIN_DBAL) {
        abstract class Type {}
        class IntegerType extends Type {}
        class SmallIntType extends Type {}
        class BigIntType extends Type {}
        class BooleanType extends Type {}
        class StringType extends Type {}
        class TextType extends Type {}
        class BlobType extends Type {}
    }
}

namespace Doctrine\DBAL\Schema {
    if (STANDIN_DBAL) {
        class Column
        {
            public function __construct(private string $name, private \Doctrine\DBAL\Types\Type $type, private bool $notnull) {}
            public function getName(): string { return $this->name; }
            public function getType(): \Doctrine\DBAL\Types\Type { return $this->type; }
            public function getNotnull(): bool { return $this->notnull; }
        }
        class StandInSchemaManager
        {
            public function __construct(private \PDO $pdo) {}
            public function tablesExist(array|string $names): bool
            {
                foreach ((array) $names as $n) {
                    $st = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND lower(name) = lower(?)");
                    $st->execute([$n]);
                    if (false === $st->fetchColumn()) { return false; }
                }
                return true;
            }
            /** @return array<string, Column> */
            public function listTableColumns(string $table): array
            {
                $out = [];
                foreach ($this->pdo->query('PRAGMA table_info('.$table.')')->fetchAll(\PDO::FETCH_ASSOC) as $c) {
                    $t = strtolower((string) $c['type']);
                    $type = match (true) {
                        str_contains($t, 'bool') => new \Doctrine\DBAL\Types\BooleanType(),
                        str_contains($t, 'bigint') => new \Doctrine\DBAL\Types\BigIntType(),
                        str_contains($t, 'smallint') => new \Doctrine\DBAL\Types\SmallIntType(),
                        str_contains($t, 'int') => new \Doctrine\DBAL\Types\IntegerType(),
                        str_contains($t, 'blob') => new \Doctrine\DBAL\Types\BlobType(),
                        str_contains($t, 'text') => new \Doctrine\DBAL\Types\TextType(),
                        default => new \Doctrine\DBAL\Types\StringType(),
                    };
                    $out[strtolower((string) $c['name'])] = new Column((string) $c['name'], $type, 1 === (int) $c['notnull']);
                }
                return $out;
            }
        }
    }
}

namespace Doctrine\DBAL {
    if (STANDIN_DBAL) {
        /** The Connection methods the bundle calls, over PDO SQLite. */
        class Connection
        {
            public \PDO $pdo;
            public function __construct() { $this->pdo = new \PDO('sqlite::memory:'); $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION); }
            private function run(string $sql, array $params): \PDOStatement
            {
                $st = $this->pdo->prepare($sql);
                foreach (array_values($params) as $i => $v) {
                    $st->bindValue($i + 1, $v, match (true) { null === $v => \PDO::PARAM_NULL, \is_int($v) => \PDO::PARAM_INT, \is_bool($v) => \PDO::PARAM_BOOL, default => \PDO::PARAM_STR });
                }
                $st->execute();
                return $st;
            }
            public function fetchAllAssociative(string $sql, array $params = []): array { return $this->run($sql, $params)->fetchAll(\PDO::FETCH_ASSOC); }
            public function fetchAssociative(string $sql, array $params = []): array|false { return $this->run($sql, $params)->fetch(\PDO::FETCH_ASSOC); }
            public function fetchOne(string $sql, array $params = []): mixed { $r = $this->run($sql, $params)->fetch(\PDO::FETCH_NUM); return false === $r ? false : $r[0]; }
            public function fetchFirstColumn(string $sql, array $params = []): array { return $this->run($sql, $params)->fetchAll(\PDO::FETCH_COLUMN); }
            public function executeStatement(string $sql, array $params = []): int { return $this->run($sql, $params)->rowCount(); }
            public function insert(string $table, array $data): int
            {
                return $this->executeStatement("INSERT INTO $table (".implode(', ', array_keys($data)).') VALUES ('.implode(', ', array_fill(0, \count($data), '?')).')', array_values($data));
            }
            public function update(string $table, array $data, array $criteria): int
            {
                $set = implode(', ', array_map(static fn ($k) => "$k = ?", array_keys($data)));
                $where = implode(' AND ', array_map(static fn ($k) => "$k = ?", array_keys($criteria)));
                return $this->executeStatement("UPDATE $table SET $set WHERE $where", [...array_values($data), ...array_values($criteria)]);
            }
            public function delete(string $table, array $criteria): int
            {
                $where = implode(' AND ', array_map(static fn ($k) => "$k = ?", array_keys($criteria)));
                return $this->executeStatement("DELETE FROM $table WHERE $where", array_values($criteria));
            }
            public function lastInsertId(): string|int|false { return $this->pdo->lastInsertId(); }
            public function beginTransaction(): bool { return $this->pdo->beginTransaction(); }
            public function commit(): bool { return $this->pdo->commit(); }
            public function rollBack(): bool { return $this->pdo->rollBack(); }
            public function isTransactionActive(): bool { return $this->pdo->inTransaction(); }
            public function createSchemaManager(): Schema\StandInSchemaManager { return new Schema\StandInSchemaManager($this->pdo); }
        }
    }
}

namespace Symfony\Component\HttpFoundation {
    if (STANDIN_HTTP) {
        class ParameterBag
        {
            public function __construct(protected array $parameters = []) {}
            public function get(string $key, mixed $default = null): mixed { return $this->parameters[$key] ?? $default; }
            public function set(string $key, mixed $value): void { $this->parameters[$key] = $value; }
            public function all(): array { return $this->parameters; }
        }
        class HeaderBag extends ParameterBag
        {
            public function get(string $key, mixed $default = null): mixed { return $this->parameters[strtolower($key)] ?? $default; }
            public function set(string $key, mixed $value): void { $this->parameters[strtolower($key)] = $value; }
        }
        class Request
        {
            public ParameterBag $query;
            public HeaderBag $headers;
            private string $method = 'GET';
            private string $path = '/';
            private string $host = 'localhost';
            private ?string $queryString = null;
            private string $content = '';
            public function __construct(array $query = [], array $request = [], array $attributes = [], array $cookies = [], array $files = [], array $server = [], $content = null)
            {
                $this->query = new ParameterBag($query);
                $this->headers = new HeaderBag();
                $this->content = (string) $content;
            }
            public static function create(string $uri, string $method = 'GET', array $parameters = [], array $cookies = [], array $files = [], array $server = [], $content = null): static
            {
                $parts = parse_url($uri);
                $q = [];
                parse_str($parts['query'] ?? '', $q);
                $r = new static('GET' === strtoupper($method) ? $q + $parameters : $q, [], [], [], [], [], $content);
                $r->method = strtoupper($method);
                $r->path = $parts['path'] ?? '/';
                $r->host = strtolower($parts['host'] ?? 'localhost');
                $r->queryString = isset($parts['query']) && '' !== $parts['query'] ? $parts['query'] : null;
                return $r;
            }
            public function getContent(): string { return $this->content; }
            public function getMethod(): string { return $this->method; }
            public function getPathInfo(): string { return $this->path; }
            public function getHost(): string { return $this->host; }
            public function getQueryString(): ?string { return $this->queryString; }
        }
        class Response
        {
            public HeaderBag $headers;
            public function __construct(protected ?string $content = '', protected int $statusCode = 200, array $headers = []) { $this->headers = new HeaderBag(array_change_key_case($headers)); }
            public function getStatusCode(): int { return $this->statusCode; }
            public function getContent(): string|false { return (string) $this->content; }
        }
        class JsonResponse extends Response
        {
            public function __construct(mixed $data = null, int $status = 200, array $headers = []) { parent::__construct((string) json_encode($data), $status, $headers + ['Content-Type' => 'application/json']); }
        }
        class RedirectResponse extends Response
        {
            public function __construct(private string $url, int $status = 302, array $headers = []) { parent::__construct('', $status, $headers + ['Location' => $url]); }
            public function getTargetUrl(): string { return $this->url; }
        }
    }
}

namespace Symfony\Component\HttpKernel\Event {
    if (STANDIN_KERNEL) {
        class RequestEvent
        {
            private ?\Symfony\Component\HttpFoundation\Response $response = null;
            public function __construct(private ?object $kernel, private \Symfony\Component\HttpFoundation\Request $request, private ?int $requestType) {}
            public function getRequest(): \Symfony\Component\HttpFoundation\Request { return $this->request; }
            public function isMainRequest(): bool { return 1 === $this->requestType; }
            public function setResponse(\Symfony\Component\HttpFoundation\Response $response): void { $this->response = $response; }
            public function getResponse(): ?\Symfony\Component\HttpFoundation\Response { return $this->response; }
        }
    }
}

namespace Symfony\Component\Filesystem {
    if (STANDIN_FS) {
        class Filesystem
        {
            public function remove(string|iterable $files): void
            {
                foreach (\is_string($files) ? [$files] : $files as $f) {
                    if (is_file($f) && !unlink($f)) { throw new \RuntimeException("Could not remove $f"); }
                }
            }
        }
    }
}

namespace Symfony\Component\Console\Attribute {
    if (STANDIN_CONSOLE) {
        #[\Attribute(\Attribute::TARGET_CLASS)]
        class AsCommand { public function __construct(public string $name, public ?string $description = null) {} }
    }
}

namespace Symfony\Component\Console\Output {
    if (STANDIN_CONSOLE) {
        interface OutputInterface
        {
            public function write(string|iterable $messages, bool $newline = false, int $options = 0);
            public function writeln(string|iterable $messages, int $options = 0);
        }
        interface ConsoleOutputInterface extends OutputInterface
        {
            public function getErrorOutput(): OutputInterface;
            public function setErrorOutput(OutputInterface $error): void;
        }
        class BufferedOutput implements OutputInterface
        {
            private string $buffer = '';
            public function write(string|iterable $messages, bool $newline = false, int $options = 0): void { foreach ((array) $messages as $m) { $this->buffer .= $m.($newline ? "\n" : ''); } }
            public function writeln(string|iterable $messages, int $options = 0): void { $this->write($messages, true, $options); }
            public function fetch(): string { $b = $this->buffer; $this->buffer = ''; return $b; }
        }
    }
}

namespace Symfony\Component\Console\Input {
    if (STANDIN_CONSOLE) {
        interface InputInterface { public function getArgument(string $name): mixed; }
        class InputArgument { public const REQUIRED = 1; public const OPTIONAL = 2; }
        class ArrayInput implements InputInterface
        {
            public function __construct(private array $parameters) {}
            public function getArgument(string $name): mixed { return $this->parameters[$name] ?? null; }
        }
    }
}

namespace Symfony\Component\Console\Command {
    if (STANDIN_CONSOLE) {
        class Command
        {
            public const SUCCESS = 0;
            public const FAILURE = 1;
            public const INVALID = 2;
            public function __construct(?string $name = null) { $this->configure(); }
            protected function configure(): void {}
            public function addArgument(string $name, ?int $mode = null, string $description = '', mixed $default = null): static { return $this; }
            protected function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int { return self::SUCCESS; }
            public function run(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output): int { return $this->execute($input, $output); }
        }
    }
}

// ---------------------------------------------------------------------------------------------------------------------------------------------
// Stand-ins for Contao, backed by the same SQLite tables. Every call is logged so the order (version before write) can be checked.
// ---------------------------------------------------------------------------------------------------------------------------------------------

namespace Contao\CoreBundle\Framework {
    class ContaoFramework
    {
        public function initialize(): void {}
        public function getAdapter(string $class): object { return new \TestAdapter($class); }
    }
}

namespace Contao {
    abstract class Model
    {
        public static ?\Doctrine\DBAL\Connection $db = null;
        protected static string $strTable = '';
        protected array $row = [];
        protected array $dirty = [];
        public static function findByPk(mixed $id): ?static
        {
            $row = self::$db->fetchAssociative('SELECT * FROM '.static::$strTable.' WHERE id = ?', [(int) $id]);
            if (false === $row) { return null; }
            $m = new static();
            $m->row = $row;
            return $m;
        }
        public function __get(string $k): mixed { return $this->row[$k] ?? null; }
        public function __set(string $k, mixed $v): void { $this->row[$k] = $v; $this->dirty[$k] = true; }
        public function __isset(string $k): bool { return isset($this->row[$k]); }
        public function save(): static
        {
            if (isset($this->row['id'])) {
                $changes = array_intersect_key($this->row, $this->dirty);
                \TestLog::$calls[] = ['save', static::$strTable, (int) $this->row['id'], $changes];
                if ([] !== $changes) { self::$db->update(static::$strTable, $changes, ['id' => (int) $this->row['id']]); }
            } else {
                self::$db->insert(static::$strTable, $this->row);
                $this->row['id'] = (int) self::$db->lastInsertId();
                \TestLog::$calls[] = ['insert', static::$strTable, $this->row['id'], $this->row];
            }
            $this->dirty = [];
            return $this;
        }
        public function delete(): int
        {
            \TestLog::$calls[] = ['delete', static::$strTable, (int) $this->row['id'], []];
            return self::$db->delete(static::$strTable, ['id' => (int) $this->row['id']]);
        }
    }
    class PageModel extends Model { protected static string $strTable = 'tl_page'; }
    class ContentModel extends Model { protected static string $strTable = 'tl_content'; }
    class Controller
    {
        public static function loadDataContainer(string $table): void { \TestLog::$calls[] = ['dca', $table, 0, []]; }
    }
    /** Stores the row's state in tl_version the way Contao does: initialize() only when the row has no version yet, create() a new number. */
    class Versions
    {
        public static ?string $failOn = null;
        private ?string $username = null;
        public function __construct(private string $table, private int $id) {}
        public function setUsername(string $u): void { $this->username = $u; }
        public function setUserId(int $id): void {}
        public function initialize(): void
        {
            if ('initialize' === self::$failOn) { throw new \RuntimeException('stand-in initialize failed'); }
            \TestLog::$calls[] = ['versions.initialize', $this->table, $this->id, $this->current()];
            if (0 === (int) Model::$db->fetchOne('SELECT COUNT(*) FROM tl_version WHERE fromTable = ? AND pid = ?', [$this->table, $this->id])) { $this->store(); }
        }
        public function create(): void
        {
            if ('create' === self::$failOn) { throw new \RuntimeException('stand-in create failed'); }
            \TestLog::$calls[] = ['versions.create', $this->table, $this->id, $this->current()];
            $this->store();
        }
        private function current(): array { return Model::$db->fetchAssociative("SELECT * FROM {$this->table} WHERE id = ?", [$this->id]) ?: []; }
        private function store(): void
        {
            $row = $this->current();
            if ([] === $row) { return; }
            $next = 1 + (int) Model::$db->fetchOne('SELECT MAX(version) FROM tl_version WHERE fromTable = ? AND pid = ?', [$this->table, $this->id]);
            Model::$db->insert('tl_version', ['pid' => $this->id, 'tstamp' => time(), 'version' => $next, 'fromTable' => $this->table, 'username' => (string) $this->username, 'data' => serialize($row)]);
        }
    }
}

namespace {
    use Doublespark\ContaoAtlasBundle\Command\TestPageCommand;
    use Doublespark\ContaoAtlasBundle\Controller\PagesController;
    use Doublespark\ContaoAtlasBundle\EventListener\RedirectListener;
    use Doublespark\ContaoAtlasBundle\Service\ContaoVersions;
    use Doublespark\ContaoAtlasBundle\Service\ImageInventory;
    use Doublespark\ContaoAtlasBundle\Service\PageContentEditor;
    use Doublespark\ContaoAtlasBundle\Service\PageMetaWriter;
    use Doublespark\ContaoAtlasBundle\Service\RedirectStore;
    use Symfony\Component\Console\Input\ArrayInput;
    use Symfony\Component\Console\Output\BufferedOutput;
    use Symfony\Component\Console\Output\ConsoleOutputInterface;
    use Symfony\Component\Console\Output\OutputInterface;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpKernel\Event\RequestEvent;

    final class TestLog { public static array $calls = []; }
    final class TestAdapter
    {
        public function __construct(private string $class) {}
        public function __call(string $method, array $args): mixed { return ($this->class)::$method(...$args); }
    }
    final class TagManager { public array $tags = []; public function invalidateTags(array $tags): void { array_push($this->tags, ...$tags); } }
    final class RewriteListenerStub { public int $calls = 0; public function onRecordsModified(): void { ++$this->calls; } }
    /** Stdout and stderr kept apart, as a real console gives them. */
    class TwoStreams extends BufferedOutput implements ConsoleOutputInterface
    {
        private OutputInterface $error;
        public function __construct() { if (method_exists(BufferedOutput::class, '__construct')) { parent::__construct(); } $this->error = new BufferedOutput(); }
        public function getErrorOutput(): OutputInterface { return $this->error; }
        public function setErrorOutput(OutputInterface $error): void { $this->error = $error; }
        public function section(): \Symfony\Component\Console\Output\ConsoleSectionOutput { throw new \LogicException('not used'); }
    }

    $fails = 0;
    $passes = 0;
    function check(string $what, bool $ok, $detail = ''): void { global $fails, $passes; echo ($ok ? 'PASS ' : 'FAIL ').$what.($ok ? '' : '  '.json_encode($detail))."\n"; if ($ok) { ++$passes; } else { ++$fails; } }

    echo 'Libraries: '.(STANDIN_DBAL ? 'DBAL stand-in' : 'doctrine/dbal').', '.(STANDIN_HTTP ? 'HttpFoundation stand-in' : 'symfony/http-foundation').', '
        .(STANDIN_CONSOLE ? 'Console stand-in' : 'symfony/console').', '.(STANDIN_KERNEL ? 'RequestEvent stand-in' : 'symfony/http-kernel')."\n";

    /**
     * One site. $shape '5' (boolean flags, no sitemap column) or '413' (char(1) flags, sitemap column); $mechanism 'atlas' (own table, created as
     * contao:migrate would) or 'url_rewrite' (tl_url_rewrite present).
     */
    function site(string $shape, string $mechanism, ?object $rewriteListener = null): object
    {
        $db = STANDIN_DBAL ? new \Doctrine\DBAL\Connection() : \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $flag = '5' === $shape ? "boolean NOT NULL default 0" : "char(1) NOT NULL default ''";
        $sitemap = '413' === $shape ? ", sitemap varchar(32) NOT NULL default 'map_default'" : '';
        $db->executeStatement("CREATE TABLE tl_page (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, sorting int NOT NULL default 0, tstamp int NOT NULL default 0,
            title varchar(255) NOT NULL default '', alias varchar(255) NOT NULL default '', type varchar(32) NOT NULL default 'regular', dns varchar(255) NOT NULL default '',
            urlPrefix varchar(128) NOT NULL default '', urlSuffix varchar(16) NOT NULL default '.html', pageTitle varchar(255) NOT NULL default '', description text NULL,
            published $flag, hide $flag, noSearch $flag, robots varchar(32) NOT NULL default '' $sitemap)");
        $db->executeStatement("CREATE TABLE tl_article (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, sorting int NOT NULL default 0, tstamp int NOT NULL default 0,
            title varchar(255) NOT NULL default '', alias varchar(255) NOT NULL default '', inColumn varchar(32) NOT NULL default 'main', published $flag)");
        $db->executeStatement("CREATE TABLE tl_content (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, ptable varchar(64) NOT NULL default '', sorting int NOT NULL default 0,
            tstamp int NOT NULL default 0, type varchar(64) NOT NULL default 'text', headline varchar(255) NOT NULL default 'a:2:{s:5:\"value\";s:0:\"\";s:4:\"unit\";s:2:\"h2\";}',
            text text NULL, cssID varchar(255) NOT NULL default '', invisible $flag)");
        $db->executeStatement("CREATE TABLE tl_version (id INTEGER PRIMARY KEY AUTOINCREMENT, pid int NOT NULL default 0, tstamp int NOT NULL default 0, version int NOT NULL default 1,
            fromTable varchar(255) NOT NULL default '', username varchar(64) NULL, data blob NULL)");
        if ('atlas' === $mechanism) {
            $db->executeStatement("CREATE TABLE tl_atlas_redirect (id INTEGER PRIMARY KEY AUTOINCREMENT, tstamp int NOT NULL default 0, host varchar(255) NOT NULL default '',
                source_path varchar(255) NOT NULL default '', target_path varchar(255) NOT NULL default '', status_code smallint NOT NULL default 301, page_id int NOT NULL default 0, created int NOT NULL default 0)");
        } else {
            $db->executeStatement("CREATE TABLE tl_url_rewrite (id INTEGER PRIMARY KEY AUTOINCREMENT, tstamp int NOT NULL default 0, name varchar(255) NOT NULL default '',
                type varchar(8) NOT NULL default '', priority int NOT NULL default 0, comment varchar(255) NOT NULL default '', inactive char(1) NOT NULL default '',
                requestHosts blob NULL, requestPath varchar(255) NOT NULL default '', requestRequirements blob NULL, requestCondition text NULL,
                responseCode int NOT NULL default 301, responseUri varchar(255) NOT NULL default '')");
        }
        $on = '5' === $shape ? 1 : '1';
        $pages = [
            [1, 0, 'root', 'root-1', 'www.example.com', 1], [2, 0, 'root', 'root-2', 'other.example.com', 2],
            [10, 1, 'regular', 'index', '', 1], [11, 1, 'regular', 'services', '', 2], [12, 11, 'regular', 'services/design', '', 1],
            [13, 12, 'regular', 'services/design/logos', '', 1], [14, 11, 'regular', 'contact-us', '', 2], [15, 1, 'regular', 'about', '', 3],
            [16, 1, 'folder', 'f', '', 4], [17, 1, 'regular', 'taken', '', 5], [18, 1, 'regular', 'xx/design', '', 6], [20, 2, 'regular', 'services-new', '', 1],
        ];
        foreach ($pages as [$id, $pid, $type, $alias, $dns, $sorting]) {
            $db->insert('tl_page', ['id' => $id, 'pid' => $pid, 'type' => $type, 'alias' => $alias, 'dns' => $dns, 'sorting' => $sorting * 128, 'title' => 'Page '.$id, 'pageTitle' => 'Title '.$id, 'description' => 'Desc '.$id, 'published' => $on]);
        }
        foreach ([[100, 15, 128, 'Main'], [101, 15, 256, 'Second'], [102, 17, 128, 'Other page']] as [$id, $pid, $sorting, $title]) {
            $db->insert('tl_article', ['id' => $id, 'pid' => $pid, 'sorting' => $sorting, 'title' => $title, 'alias' => 'art-'.$id, 'inColumn' => 'main', 'published' => $on]);
        }
        $h = static fn (string $v, string $u = 'h2'): string => serialize(['value' => $v, 'unit' => $u]);
        foreach ([
            [1000, 100, 'tl_article', 128, 'text', $h('Hello'), '<p>a</p>', serialize(['intro', 'lead'])],
            [1001, 100, 'tl_article', 256, 'headline', $h('A heading', 'h3'), null, ''],
            [1002, 100, 'tl_article', 384, 'image', $h(''), null, ''],
            [1003, 1002, 'tl_content', 128, 'text', $h('nested'), '<p>n</p>', ''],
            [1004, 100, '', 512, 'text', 'Plain old headline', '<p>old</p>', ''],
            [1010, 101, 'tl_article', 128, 'text', $h('Second article'), '<p>s</p>', ''],
            [1020, 102, 'tl_article', 128, 'text', $h('Other'), '<p>o</p>', ''],
        ] as [$id, $pid, $ptable, $sorting, $type, $headline, $text, $css]) {
            $db->insert('tl_content', ['id' => $id, 'pid' => $pid, 'ptable' => $ptable, 'sorting' => $sorting, 'type' => $type, 'headline' => $headline, 'text' => $text, 'cssID' => $css]);
        }

        \Contao\Model::$db = $db;
        \Contao\Versions::$failOn = null;
        TestLog::$calls = [];
        $cacheDir = sys_get_temp_dir().'/atlas-pages-write-'.bin2hex(random_bytes(4));
        mkdir($cacheDir);
        foreach (RedirectStore::ROUTER_CACHE_FILES as $f) { file_put_contents("$cacheDir/$f", '<?php return [];'); }
        $GLOBALS['cache_dirs'][] = $cacheDir;

        $framework = new \Contao\CoreBundle\Framework\ContaoFramework();
        $tags = new TagManager();
        $versions = new ContaoVersions($framework, $db);
        $store = new RedirectStore($db, $cacheDir, $rewriteListener);
        $writer = new PageMetaWriter($db, $framework, $tags, $versions, $store);
        $editor = new PageContentEditor($db, $framework, $versions, $writer, $tags);

        return (object) ['db' => $db, 'tags' => $tags, 'cacheDir' => $cacheDir, 'store' => $store, 'writer' => $writer, 'shape' => $shape, 'mechanism' => $mechanism,
            'controller' => new PagesController($writer, hash('sha256', 'tok'), $editor), 'listener' => new RedirectListener($db)];
    }

    function call(object $s, string $method, string $path, ?array $body = null, string $action = ''): array
    {
        $r = Request::create('http://localhost'.$path, $method, [], [], [], [], null === $body ? null : json_encode($body));
        $r->headers->set('Authorization', 'Bearer tok');
        $s->tags->tags = [];
        \Contao\Model::$db = $s->db; // the Contao stand-ins share one connection: point it at the site under test
        preg_match('#^/atlas-api/pages/(\d+)#', $path, $m);
        $id = (int) ($m[1] ?? 0);
        $res = match ($action) {
            'show' => $s->controller->show($r),
            'update' => $s->controller->update($r, $id),
            'content' => $s->controller->content($r, $id),
            'contentWrite' => $s->controller->contentWrite($r, $id),
        };
        return [$res->getStatusCode(), json_decode((string) $res->getContent(), true)];
    }
    function put(object $s, int $id, array $body): array { return call($s, 'POST', "/atlas-api/pages/$id", $body, 'update'); }
    function ops(object $s, int $id, array $ops): array { return call($s, 'POST', "/atlas-api/pages/$id/content", ['operations' => $ops], 'contentWrite'); }
    function readContent(object $s, int $id): array { return call($s, 'GET', "/atlas-api/pages/$id/content", null, 'content'); }
    function alias(object $s, int $id): string { return (string) $s->db->fetchOne('SELECT alias FROM tl_page WHERE id = ?', [$id]); }
    /** A fingerprint of every table the writes touch, to prove "nothing changed". */
    function snapshot(object $s): string
    {
        $out = '';
        foreach (['tl_page', 'tl_article', 'tl_content', 'tl_version', 'atlas' === $s->mechanism ? 'tl_atlas_redirect' : 'tl_url_rewrite'] as $t) {
            if ($s->db->createSchemaManager()->tablesExist([$t])) { $out .= $t.json_encode($s->db->fetchAllAssociative("SELECT * FROM $t ORDER BY id")); }
        }
        return md5($out);
    }
    function rules(object $s): array
    {
        return 'atlas' === $s->mechanism
            ? $s->db->fetchAllAssociative('SELECT id, host, source_path AS src, target_path AS dst, status_code AS on_ FROM tl_atlas_redirect ORDER BY id')
            : $s->db->fetchAllAssociative('SELECT id, requestHosts AS host, requestPath AS src, responseUri AS dst, inactive, name, type, priority, responseCode, requestRequirements FROM tl_url_rewrite ORDER BY id');
    }
    function ruleOn(object $s, array $rule): bool { return 'atlas' === $s->mechanism ? (int) $rule['on_'] > 0 : '' === (string) $rule['inactive']; }
    /** The position in the log of the first entry matching. */
    function logAt(string $kind, string $table, int $id): int
    {
        foreach (TestLog::$calls as $i => [$k, $t, $rid]) { if ($k === $kind && $t === $table && $rid === $id) { return $i; } }
        return -1;
    }
    function event(Request $r, bool $main = true): RequestEvent
    {
        if (STANDIN_KERNEL) { return new RequestEvent(null, $r, $main ? 1 : 2); }
        $kernel = new class implements \Symfony\Component\HttpKernel\HttpKernelInterface {
            public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): \Symfony\Component\HttpFoundation\Response { return new \Symfony\Component\HttpFoundation\Response(); }
        };
        return new RequestEvent($kernel, $r, $main ? 1 : 2);
    }
    function visit(object $s, string $url, string $method = 'GET', bool $main = true): ?array
    {
        $e = event(Request::create($url, $method), $main);
        ($s->listener)($e);
        $res = $e->getResponse();
        return null === $res ? null : [$res->getStatusCode(), $res->headers->get('Location')];
    }

    // =========================================================================================================================================
    // Item 2 and 4: the address change, both mechanisms.
    // =========================================================================================================================================
    foreach (['atlas', 'url_rewrite'] as $mech) {
        $T = "[$mech]";
        $s = site('5', $mech);

        // GET ?url= carries url.
        [$st, $a] = call($s, 'GET', '/atlas-api/pages?url='.rawurlencode('https://www.example.com/services/design.html'), null, 'show');
        check("$T GET ?url= answers the page with its public url", 200 === $st && 12 === $a['id'] && 'https://www.example.com/services/design.html' === $a['url'], [$st, $a]);

        // The rename, with descendants.
        [$st, $a] = put($s, 11, ['alias' => 'what-we-do']);
        check("$T alias change answers 200 with the new alias and url", 200 === $st && 'what-we-do' === $a['alias'] && 'https://www.example.com/what-we-do.html' === $a['url'], [$st, $a]);
        check("$T previous carries the old alias, url and meta", 'services' === $a['previous']['alias'] && 'https://www.example.com/services.html' === $a['previous']['url'] && 'Title 11' === $a['previous']['pageTitle'] && 'Desc 11' === $a['previous']['description'], $a['previous'] ?? null);
        check("$T saved: alias in the database", 'what-we-do' === alias($s, 11));
        $d = array_column($a['descendants'], null, 'id');
        check("$T descendants under the old prefix renamed (12, 13), a sibling alias without the prefix left alone (14)",
            2 === count($d) && 'what-we-do/design' === $d[12]['alias'] && 'services/design' === $d[12]['previous_alias'] && 'what-we-do/design/logos' === $d[13]['alias']
            && 'https://www.example.com/services/design/logos.html' === $d[13]['previous_url'] && 'https://www.example.com/what-we-do/design/logos.html' === $d[13]['url']
            && 'what-we-do/design' === alias($s, 12) && 'contact-us' === alias($s, 14), $a['descendants']);
        $r = $a['redirects'];
        check("$T one 301 per changed page, paths, host, mechanism, ids",
            3 === count($r) && '/services.html' === $r[0]['from'] && '/what-we-do.html' === $r[0]['to'] && 'www.example.com' === $r[0]['host'] && 301 === $r[0]['status']
            && $mech === $r[0]['mechanism'] && $r[0]['id'] > 0 && '/services/design.html' === $r[1]['from'] && '/what-we-do/design.html' === $r[1]['to'], $r);
        $v = array_map(static fn ($x) => $x['table'].'.'.$x['id'].'@'.$x['version'], $a['versions']);
        check("$T a version per changed page (initialize stores 1, create records 2)", ['tl_page.11@2', 'tl_page.12@2', 'tl_page.13@2'] === $v, $v);
        check("$T Contao's DCA loaded before the version step", logAt('dca', 'tl_page', 0) >= 0 && logAt('dca', 'tl_page', 0) < logAt('versions.initialize', 'tl_page', 11));
        $init = logAt('versions.initialize', 'tl_page', 11);
        check("$T version initialised before the write, with the old state", $init >= 0 && $init < logAt('save', 'tl_page', 11) && 'services' === TestLog::$calls[$init][3]['alias']
            && logAt('save', 'tl_page', 11) < logAt('versions.create', 'tl_page', 11), TestLog::$calls);
        check("$T cache tags for the page and each renamed descendant, cleared", ['contao.db.tl_page.11', 'contao.db.tl_page.12', 'contao.db.tl_page.13'] === $a['cache_tags'] && true === $a['cache_cleared']
            && $a['cache_tags'] === $s->tags->tags, [$a['cache_tags'], $s->tags->tags]);
        if ('atlas' === $mech) {
            check("$T own table: router_cache_cleared is null and the router cache files are untouched", null === $a['router_cache_cleared'] && is_file($s->cacheDir.'/url_matching_routes.php'), $a['router_cache_cleared']);
            $rows = rules($s);
            check("$T own table: rows hold host, source, target, 301, page id", 3 === count($rows) && 'www.example.com' === $rows[0]['host'] && '/services.html' === $rows[0]['src'] && 301 === (int) $rows[0]['on_']
                && 11 === (int) $s->db->fetchOne('SELECT page_id FROM tl_atlas_redirect WHERE id = ?', [$rows[0]['id']]), $rows);
        } else {
            check("$T url_rewrite: router_cache_cleared true and the router cache files deleted", true === $a['router_cache_cleared'] && !is_file($s->cacheDir.'/url_matching_routes.php')
                && !is_file($s->cacheDir.'/url_generating_routes.php.meta'), [$a['router_cache_cleared'], scandir($s->cacheDir)]);
            $row = rules($s)[0];
            check("$T url_rewrite: the rule's columns (name, basic, priority 0, active, hosts, requirements, 301 as a number)",
                'Atlas: /services.html -> /what-we-do.html' === $row['name'] && 'basic' === $row['type'] && 0 === (int) $row['priority'] && '' === $row['inactive']
                && serialize(['www.example.com']) === $row['host'] && serialize([]) === $row['requestRequirements'] && 301 === $row['responseCode'] && '/services.html' === $row['src'], $row);
        }

        // Unchanged alias plus a title: no redirect, one version, same answer shape.
        $before = count(rules($s));
        [$st, $a] = put($s, 15, ['alias' => 'about', 'pageTitle' => 'New about title']);
        check("$T an alias equal to the current one makes no redirect and renames nothing", 200 === $st && [] === $a['redirects'] && [] === $a['descendants'] && $before === count(rules($s))
            && 'New about title' === $a['pageTitle'] && 1 === count($a['versions']) && null === $a['router_cache_cleared'], [$st, $a]);
        [$st, $a] = put($s, 15, ['alias' => 'about']);
        check("$T only the same alias sent: nothing saved, no version", 200 === $st && [] === $a['versions'] && [] === $a['cache_tags'] && false === $a['cache_cleared'], [$st, $a]);

        // Malformed aliases: 422 field alias, nothing changed.
        $snap = snapshot($s);
        $bad = ['', '   ', '/lead', 'trail/', 'a//b', 'a/./b', 'a/../b', '..', '123', '12.5', str_repeat('a', 256), 'has space', 'q?x', 'semi;colon', "tab\tx", 'ünï/../x'];
        $all = true;
        $seen = [];
        foreach ($bad as $alias) {
            [$st, $a] = put($s, 15, ['alias' => $alias]);
            $ok = 422 === $st && 'alias' === ($a['field'] ?? null);
            $all = $all && $ok;
            if (!$ok) { $seen[] = [$alias, $st, $a]; }
        }
        check("$T ".count($bad).' malformed aliases each refused 422 with field alias', $all, $seen);
        check("$T nothing changed by the malformed aliases", $snap === snapshot($s));

        // Wrong type and empty body: 400.
        [$st] = put($s, 15, ['alias' => 12]);
        [$st2] = put($s, 15, ['other' => 'x']);
        check("$T alias that is not a string is 400, nothing sent is 400", 400 === $st && 400 === $st2, [$st, $st2]);
        [$st] = put($s, 999, ['alias' => 'x']);
        check("$T no such page is 404", 404 === $st);

        // Duplicate under the same root: 422; the same alias under another root: allowed.
        [$st, $a] = put($s, 15, ['alias' => 'taken']);
        check("$T an alias another page in the same site has is 422 naming it", 422 === $st && 'alias' === $a['field'] && str_contains($a['error'], 'page 17') && $snap === snapshot($s), [$st, $a]);
        [$st, $a] = put($s, 15, ['alias' => 'contact-us']);
        check("$T a nested page's alias counts as the same site", 422 === $st && str_contains($a['error'], 'page 14'), [$st, $a]);

        // Root, folder and home page refused.
        [$st1, $a1] = put($s, 1, ['alias' => 'new-root']);
        [$st2, $a2] = put($s, 16, ['alias' => 'new-folder']);
        [$st3, $a3] = put($s, 10, ['alias' => 'home']);
        check("$T root, folder and home page alias changes refused 422 field alias, nothing changed",
            422 === $st1 && 422 === $st2 && 422 === $st3 && 'alias' === $a1['field'] && 'alias' === $a3['field'] && $snap === snapshot($s), [$st1, $a1, $st2, $st3]);

        // A descendant whose new alias collides: refused, nothing changed (the page itself not renamed either).
        $s2 = site('5', $mech);
        $snap2 = snapshot($s2);
        [$st, $a] = put($s2, 11, ['alias' => 'xx']);
        check("$T a descendant's new alias already used (page 18 has xx/design): 422, nothing changed", 422 === $st && str_contains($a['error'], 'page 18') && $snap2 === snapshot($s2) && 'services' === alias($s2, 11), [$st, $a]);

        // Unicode letters are allowed; another root's alias does not conflict.
        [$st, $a] = put($s2, 15, ['alias' => 'über-uns']);
        check("$T unicode letters accepted", 200 === $st && 'über-uns' === alias($s2, 15) && '/über-uns.html' === $a['redirects'][0]['to'], [$st, $a]);
        [$st, $a] = put($s2, 15, ['alias' => 'services-new']);
        check("$T an alias used only under another root is allowed", 200 === $st && 'services-new' === alias($s2, 15), [$st, $a]);

        // Chains: the earlier rule to the old address is pointed at the new one.
        if ('url_rewrite' === $mech) {
            // A rule a person entered without the leading slash, pointing at the page as it is now.
            $s->db->insert('tl_url_rewrite', ['name' => 'by hand', 'type' => 'basic', 'inactive' => '', 'requestHosts' => serialize([]), 'requestPath' => 'old-what', 'responseCode' => 301, 'responseUri' => '/what-we-do.html']);
        }
        [$st, $a] = put($s, 11, ['alias' => 'our-work']);
        $c = array_column($a['redirects_collapsed'], null, 'from');
        check("$T chain collapsed: /services.html now answers straight to /our-work.html",
            200 === $st && isset($c['/services.html']) && '/what-we-do.html' === $c['/services.html']['previous_to'] && '/our-work.html' === $c['/services.html']['to'] && $c['/services.html']['id'] > 0, $a['redirects_collapsed'] ?? [$st, $a]);
        if ('url_rewrite' === $mech) {
            check("$T a hand-made url-rewrite rule (no leading slash) to the old address is collapsed too", isset($c['old-what']) && '/our-work.html' === $c['old-what']['to'], $a['redirects_collapsed']);
        }
        $byRule = array_column(rules($s), null, 'src');
        check("$T the database agrees: no rule still points at /what-we-do.html", '/our-work.html' === $byRule['/services.html']['dst'] && !in_array('/what-we-do.html', array_column(rules($s), 'dst'), true), rules($s));

        // Loop: renaming back to services. The rule /services.html -> ... is switched off, not collapsed into a self-redirect.
        [$st, $a] = put($s, 11, ['alias' => 'services']);
        $off = array_column($a['redirects_deactivated'], null, 'from');
        $byRule = [];
        foreach (rules($s) as $rule) { $byRule[$rule['src']][] = $rule; }
        check("$T loop: the rule from the new address is switched off and reported",
            200 === $st && isset($off['/services.html']) && !in_array('/services.html', array_column($a['redirects_collapsed'], 'from'), true)
            && !ruleOn($s, $byRule['/services.html'][0]), [$a['redirects_deactivated'] ?? null, $a['redirects_collapsed'] ?? null]);
        $active = array_values(array_filter(rules($s), static fn ($r) => ruleOn($s, $r)));
        $loops = array_filter($active, static fn ($r) => $r['src'] === $r['dst']);
        check("$T no active rule redirects an address to itself, and /what-we-do.html and /our-work.html both answer /services.html",
            [] === $loops && in_array('/our-work.html', array_column($active, 'src'), true)
            && [] === array_filter($active, static fn ($r) => in_array($r['src'], ['/our-work.html', '/what-we-do.html'], true) && '/services.html' !== $r['dst']), $active);

        // Version step failures: nothing written, 500 naming the step.
        foreach (['initialize', 'create'] as $step) {
            $snap = snapshot($s);
            \Contao\Versions::$failOn = $step;
            [$st, $a] = put($s, 15, ['alias' => 'never-'.$step, 'pageTitle' => 'never']);
            \Contao\Versions::$failOn = null;
            check("$T version step $step throws: 500 naming the version step, nothing written (no alias, no redirect, no version)",
                500 === $st && 'versions' === $a['step'] && $step === $a['version_step'] && 'about' === alias($s, 15) && $snap === snapshot($s), [$st, $a]);
        }

        // The listener (own table only answers its own rules).
        if ('atlas' === $mech) {
            $hit = visit($s, 'https://www.example.com/what-we-do.html?utm=1');
            check("$T listener: an old address answers 301 to the new path, query kept", [301, '/services.html?utm=1'] === $hit, $hit);
            $hit = visit($s, 'https://www.example.com/what-we-do/design.html');
            check("$T listener: a descendant's old address answers 301 to its current address", [301, '/services/design.html'] === $hit, $hit);
            check("$T listener: a switched-off rule does not answer (the page is there again)", null === visit($s, 'https://www.example.com/services.html'));
            check("$T listener: another host is not answered by a host rule", null === visit($s, 'https://other.example.com/what-we-do.html'));
            check("$T listener: POST is not redirected", null === visit($s, 'https://www.example.com/what-we-do.html', 'POST'));
            check("$T listener: a sub-request is not redirected", null === visit($s, 'https://www.example.com/what-we-do.html', 'GET', false));
            check("$T listener: HEAD is redirected", 301 === (visit($s, 'https://www.example.com/what-we-do.html', 'HEAD')[0] ?? null));
            $s->db->insert('tl_atlas_redirect', ['host' => '', 'source_path' => '/any-host.html', 'target_path' => '/about.html', 'status_code' => 301]);
            check("$T listener: a rule for any host answers every host", [301, '/about.html'] === visit($s, 'https://other.example.com/any-host.html'));
        }
        $cleanups[] = $s;
    }

    // url-rewrite's own listener clears the router cache when it is a service.
    $stub = new RewriteListenerStub();
    $s = site('5', 'url_rewrite', $stub);
    [$st, $a] = put($s, 15, ['alias' => 'about-us']);
    check("[url_rewrite] url-rewrite's own cache clearing is used when its listener is available", 200 === $st && true === $a['router_cache_cleared'] && 1 === $stub->calls && is_file($s->cacheDir.'/url_matching_routes.php'), [$a['router_cache_cleared'] ?? null, $stub->calls]);

    // The own table missing (contao:migrate not run): refused before anything is written; the listener stays quiet.
    $s = site('5', 'atlas');
    $s->db->executeStatement('DROP TABLE tl_atlas_redirect');
    $snap = snapshot($s);
    [$st, $a] = put($s, 15, ['alias' => 'about-us']);
    check('[atlas] without tl_atlas_redirect: 500 naming contao:migrate, nothing written', 500 === $st && str_contains($a['message'], 'contao:migrate') && $snap === snapshot($s) && 'about' === alias($s, 15), [$st, $a]);
    check('[atlas] without tl_atlas_redirect: the listener does nothing', null === visit($s, 'https://www.example.com/about.html'));

    // A site with no dns on its root: url and redirects are paths, host null.
    $s = site('5', 'atlas');
    $s->db->executeStatement("UPDATE tl_page SET dns = '', urlPrefix = 'en', urlSuffix = '' WHERE id = 1");
    [$st, $a] = put($s, 15, ['alias' => 'about-us']);
    check('no dns, prefix en, no suffix: url is the path /en/about-us, the redirect is /en/about -> /en/about-us for any host',
        200 === $st && '/en/about-us' === $a['url'] && '/en/about' === $a['previous']['url'] && '/en/about' === $a['redirects'][0]['from'] && null === $a['redirects'][0]['host'], [$st, $a]);
    check('no dns: the listener answers any host', [301, '/en/about-us'] === visit($s, 'https://whatever.example/en/about'));

    // =========================================================================================================================================
    // Item 3 and 4: page content, both table shapes.
    // =========================================================================================================================================
    foreach (['5', '413'] as $shape) {
        $T = "[content $shape]";
        $s = site($shape, 'atlas');

        [$st, $a] = readContent($s, 15);
        $art = $a['articles'] ?? [];
        $ids = array_map(static fn ($e) => $e['id'], $art[0]['elements'] ?? []);
        check("$T read: articles by sorting, elements by sorting, nested element left out, old empty-ptable row included",
            200 === $st && 15 === $a['page_id'] && 'https://www.example.com/about.html' === $a['url'] && [100, 101] === array_column($art, 'id') && [1000, 1001, 1002, 1004] === $ids, [$st, $a]);
        $e = $art[0]['elements'];
        check("$T read: element shape (headline unit/value, css pair, invisible, position, writable)",
            ['unit' => 'h2', 'value' => 'Hello'] === $e[0]['headline'] && '<p>a</p>' === $e[0]['text'] && 'intro' === $e[0]['css_id'] && 'lead' === $e[0]['css_class']
            && false === $e[0]['invisible'] && 0 === $e[0]['position'] && 3 === $e[3]['position'] && 100 === $e[0]['article_id'] && 128 === $e[0]['sorting']
            && ['unit' => 'h3', 'value' => 'A heading'] === $e[1]['headline'] && true === $e[1]['writable'] && false === $e[2]['writable'] && 'image' === $e[2]['type']
            && ['unit' => 'h2', 'value' => 'Plain old headline'] === $e[3]['headline'], $e);
        check("$T read: article fields", 'Main' === $art[0]['title'] && 'art-100' === $art[0]['alias'] && 'main' === $art[0]['inColumn'] && 128 === $art[0]['sorting'] && true === $art[0]['published'], $art[0]);
        [$st] = readContent($s, 999);
        check("$T read: no such page is 404", 404 === $st);

        // update
        TestLog::$calls = [];
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1000, 'headline' => ['unit' => 'h3', 'value' => 'New'], 'text' => '<p>b</p>']]);
        $r = $a['results'][0] ?? [];
        check("$T update: previous and now, saved", 200 === $st && 'update' === $r['op'] && 1000 === $r['element_id'] && 'Hello' === $r['previous']['headline']['value']
            && ['unit' => 'h3', 'value' => 'New'] === $r['now']['headline'] && '<p>b</p>' === $r['now']['text'] && 0 === $r['now']['position']
            && serialize(['unit' => 'h3', 'value' => 'New']) === $s->db->fetchOne('SELECT headline FROM tl_content WHERE id = 1000'), [$st, $a]);
        check("$T update: version initialised before the save and created after", logAt('versions.initialize', 'tl_content', 1000) < logAt('save', 'tl_content', 1000)
            && logAt('versions.initialize', 'tl_content', 1000) >= 0 && logAt('save', 'tl_content', 1000) < logAt('versions.create', 'tl_content', 1000)
            && [['table' => 'tl_content', 'id' => 1000, 'version' => 2]] === $a['versions'], [$a['versions'] ?? null, TestLog::$calls]);
        check("$T update: cache tags for the element, its article and the page", ['contao.db.tl_content.1000', 'contao.db.tl_article.100', 'contao.db.tl_page.15'] === $a['cache_tags'] && true === $a['cache_cleared']
            && $a['cache_tags'] === $s->tags->tags, $a['cache_tags'] ?? null);
        check("$T update: the answer carries the read after the write", 'New' === $a['content']['articles'][0]['elements'][0]['headline']['value']);
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1001, 'headline' => 'Plain string']]);
        check("$T update: a plain string headline is an h2", 200 === $st && ['unit' => 'h2', 'value' => 'Plain string'] === $a['results'][0]['now']['headline'], [$st, $a]);

        // refusals on update
        $snap = snapshot($s);
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1002, 'headline' => 'x']]);
        check("$T update of a non-text type (image) is 422 naming the index, nothing changed", 422 === $st && 0 === $a['index'] && $snap === snapshot($s), [$st, $a]);
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1001, 'text' => '<p>x</p>']]);
        check("$T text on a headline element is 400, nothing changed", 400 === $st && $snap === snapshot($s), [$st, $a]);
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1020, 'text' => '<p>x</p>']]);
        check("$T an element on another page is 404", 404 === $st && $snap === snapshot($s), [$st, $a]);
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1003, 'text' => '<p>x</p>']]);
        check("$T a nested element (inside an element group) counts as not on this page: 404", 404 === $st && $snap === snapshot($s), [$st, $a]);

        // malformed: 400 naming the index, nothing changed (a valid operation before it is not applied either)
        $malformed = [
            [['op' => 'bogus']],
            [['op' => 'update', 'element_id' => '1000', 'text' => 'x']],
            [['op' => 'update', 'element_id' => 1000]],
            [['op' => 'update', 'element_id' => 1000, 'headline' => ['unit' => 'h7', 'value' => 'x']]],
            [['op' => 'update', 'element_id' => 1000, 'headline' => str_repeat('x', 250)]],
            [['op' => 'update', 'element_id' => 1000, 'text' => 5]],
            [['op' => 'add', 'article_id' => 100, 'position' => -1, 'type' => 'text', 'text' => 'x']],
            [['op' => 'add', 'article_id' => 100, 'position' => 0, 'type' => 'image', 'text' => 'x']],
            [['op' => 'add', 'article_id' => 100, 'position' => 0, 'type' => 'text']],
            [['op' => 'add', 'article_id' => 100, 'position' => 0, 'type' => 'headline', 'headline' => 'h', 'text' => 'x']],
            [['op' => 'add', 'article_id' => 100, 'position' => 0, 'type' => 'text', 'text' => 'x', 'css_id' => '1bad']],
            [['op' => 'add', 'article_id' => 100, 'position' => 0, 'type' => 'text', 'text' => 'x', 'css_class' => 'a;b']],
            [['op' => 'move', 'element_id' => 1000]],
            [['op' => 'remove']],
            ['not an object'],
        ];
        $all = true;
        $seen = [];
        foreach ($malformed as $n => $list) {
            [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1000, 'text' => '<p>should not land</p>'], ...$list]);
            $ok = 400 === $st && 1 === ($a['index'] ?? null) && str_contains($a['error'], 'operations[1]');
            $all = $all && $ok;
            if (!$ok) { $seen[] = [$n, $st, $a]; }
        }
        check("$T ".count($malformed).' malformed operations each 400 naming index 1, the valid one before it not applied', $all && $snap === snapshot($s), $seen);
        [$st1] = ops($s, 15, []);
        [$st2] = ops($s, 15, array_fill(0, 21, ['op' => 'remove', 'element_id' => 1000]));
        [$st3] = call($s, 'POST', '/atlas-api/pages/15/content', ['nothing' => 1], 'contentWrite');
        check("$T no operations, 21 operations, and no operations key are 400", 400 === $st1 && 400 === $st2 && 400 === $st3 && $snap === snapshot($s), [$st1, $st2, $st3]);

        // add
        TestLog::$calls = [];
        [$st, $a] = ops($s, 15, [['op' => 'add', 'article_id' => 100, 'position' => 1, 'type' => 'text', 'headline' => 'Added', 'text' => '<p>new</p>', 'css_id' => 'new-block', 'css_class' => 'wide dark']]);
        $r = $a['results'][0] ?? [];
        $new = (int) ($r['element_id'] ?? 0);
        $order = array_map(static fn ($e) => [$e['id'], $e['sorting'], $e['position']], $a['content']['articles'][0]['elements'] ?? []);
        check("$T add: new id, previous null, placed at position 1, the article renumbered 128, 256, ...", 200 === $st && $new > 1020 && null === $r['previous'] && 1 === $r['now']['position']
            && [[1000, 128, 0], [$new, 256, 1], [1001, 384, 2], [1002, 512, 3], [1004, 640, 4]] === $order, [$st, $a]);
        $raw = $s->db->fetchAssociative('SELECT * FROM tl_content WHERE id = ?', [$new]);
        check("$T add: stored as Contao keeps it (ptable, serialised headline and cssID, invisible in the column's type)",
            'tl_article' === $raw['ptable'] && 100 === (int) $raw['pid'] && serialize(['unit' => 'h2', 'value' => 'Added']) === $raw['headline'] && serialize(['new-block', 'wide dark']) === $raw['cssID']
            && ('5' === $shape ? 0 === $raw['invisible'] : '' === $raw['invisible']), $raw);
        check("$T add: a version for the new element", [['table' => 'tl_content', 'id' => $new, 'version' => 2]] === $a['versions'] || [['table' => 'tl_content', 'id' => $new, 'version' => 1]] === $a['versions'], $a['versions']);
        [$st, $a] = ops($s, 15, [['op' => 'add', 'article_id' => 100, 'position' => 99, 'type' => 'headline', 'headline' => ['unit' => 'h4', 'value' => 'Last']]]);
        $els = $a['content']['articles'][0]['elements'] ?? [];
        check("$T add: a position past the end appends; a headline element", 200 === $st && 'Last' === end($els)['headline']['value'] && 'headline' === end($els)['type'] && 768 === end($els)['sorting'], [$st, $a]);
        $snap = snapshot($s);
        [$st, $a] = ops($s, 15, [['op' => 'add', 'article_id' => 102, 'position' => 0, 'type' => 'text', 'text' => 'x']]);
        check("$T add: an article on another page is 404, nothing changed", 404 === $st && $snap === snapshot($s), [$st, $a]);

        // move across articles
        [$st, $a] = ops($s, 15, [['op' => 'move', 'element_id' => 1010, 'article_id' => 100, 'position' => 0]]);
        $r = $a['results'][0] ?? [];
        $first = $a['content']['articles'][0]['elements'] ?? [];
        $second = $a['content']['articles'][1]['elements'] ?? [];
        check("$T move: to the top of another article, both articles renumbered, previous names the old article", 200 === $st && 101 === $r['previous']['article_id'] && 100 === $r['now']['article_id']
            && 0 === $r['now']['position'] && 1010 === $first[0]['id'] && [128, 256, 384, 512, 640, 768, 896] === array_column($first, 'sorting') && [] === $second
            && in_array('contao.db.tl_article.101', $a['cache_tags'], true) && in_array('contao.db.tl_article.100', $a['cache_tags'], true), [$st, $a]);
        [$st, $a] = ops($s, 15, [['op' => 'move', 'element_id' => 1002, 'position' => 0]]);
        check("$T move: any type (an image) within its article", 200 === $st && 1002 === $a['content']['articles'][0]['elements'][0]['id'], [$st, $a]);

        // remove
        TestLog::$calls = [];
        [$st, $a] = ops($s, 15, [['op' => 'remove', 'element_id' => 1001]]);
        $r = $a['results'][0] ?? [];
        $remaining = $a['content']['articles'][0]['elements'] ?? [];
        check("$T remove: now null, previous kept, gone from the database, the rest renumbered", 200 === $st && null === $r['now'] && 'headline' === $r['previous']['type']
            && false === $s->db->fetchOne('SELECT id FROM tl_content WHERE id = 1001') && array_map(static fn ($n) => 128 * $n, range(1, count($remaining))) === array_column($remaining, 'sorting'), [$st, $a]);
        check("$T remove: the element's history is kept (initialised before the delete)", logAt('versions.initialize', 'tl_content', 1001) < logAt('delete', 'tl_content', 1001)
            && (int) $s->db->fetchOne("SELECT COUNT(*) FROM tl_version WHERE fromTable = 'tl_content' AND pid = 1001") >= 1 && 1001 === $a['versions'][0]['id'] && $a['versions'][0]['version'] >= 1, TestLog::$calls);
        $snap = snapshot($s);
        [$st, $a] = ops($s, 15, [['op' => 'remove', 'element_id' => 1002]]);
        check("$T remove of a non-text type (image) is 422, nothing changed", 422 === $st && $snap === snapshot($s), [$st, $a]);

        // In order, one transaction: a later failure rolls back the earlier operations.
        [$st, $a] = ops($s, 15, [['op' => 'remove', 'element_id' => 1000], ['op' => 'update', 'element_id' => 1000, 'text' => 'x']]);
        check("$T an operation on an element an earlier one removed is 404 naming its index, and the removal is rolled back", 404 === $st && 1 === $a['index'] && $snap === snapshot($s)
            && false !== $s->db->fetchOne('SELECT id FROM tl_content WHERE id = 1000'), [$st, $a]);
        \Contao\Versions::$failOn = 'create';
        [$st, $a] = ops($s, 15, [['op' => 'update', 'element_id' => 1000, 'text' => '<p>never</p>']]);
        \Contao\Versions::$failOn = null;
        check("$T the version step failing is a 500 naming it, nothing written", 500 === $st && 'versions' === $a['step'] && $snap === snapshot($s), [$st, $a]);

        // Several in order.
        [$st, $a] = ops($s, 15, [
            ['op' => 'add', 'article_id' => 101, 'position' => 0, 'type' => 'text', 'text' => '<p>one</p>'],
            ['op' => 'add', 'article_id' => 101, 'position' => 0, 'type' => 'text', 'text' => '<p>two</p>'],
            ['op' => 'update', 'element_id' => 1000, 'text' => '<p>three</p>'],
        ]);
        $second = $a['content']['articles'][1]['elements'] ?? [];
        check("$T several operations applied in order (the second add lands above the first)", 200 === $st && 3 === count($a['results']) && ['<p>two</p>', '<p>one</p>'] === array_column($second, 'text')
            && 3 === count($a['versions']), [$st, $a]);
        $cleanups[] = $s;
    }

    // =========================================================================================================================================
    // Item 5: atlas:test-page.
    // =========================================================================================================================================
    foreach (['5', '413'] as $shape) {
        $T = "[test-page $shape]";
        $s = site($shape, 'atlas');
        $cmd = new TestPageCommand($s->db, $s->writer, $s->store);
        $run = static function (string $action) use ($cmd): array { $o = new TwoStreams(); $code = $cmd->run(new ArrayInput(['action' => $action]), $o); return [$code, $o->fetch(), $o->getErrorOutput()->fetch()]; };

        $pagesBefore = (int) $s->db->fetchOne('SELECT COUNT(*) FROM tl_page');
        [$code, $out, $err] = $run('create');
        $id = (int) trim($out);
        check("$T create: stdout is the page id only, one line", 0 === $code && 1 === preg_match('/^\d+\n$/', $out) && $id > 20 && '' !== $err, [$code, $out, $err]);
        $page = $s->db->fetchAssociative('SELECT * FROM tl_page WHERE id = ?', [$id]);
        $flagOn = '5' === $shape ? 1 : '1';
        $flagOff = '5' === $shape ? 0 : '';
        check("$T create: under the first root, unpublished, hidden, noSearch, noindex,nofollow".('413' === $shape ? ', sitemap map_never' : ''),
            1 === (int) $page['pid'] && 'Atlas write test' === $page['title'] && 'atlas-write-test' === $page['alias'] && 'regular' === $page['type'] && $flagOff === $page['published']
            && $flagOn === $page['hide'] && $flagOn === $page['noSearch'] && 'noindex,nofollow' === $page['robots'] && ('413' !== $shape || 'map_never' === $page['sitemap']), $page);
        [$st, $a] = readContent($s, $id);
        $el = $a['articles'][0]['elements'][0] ?? [];
        check("$T create: one published article holding one text element, shown by the content read",
            200 === $st && 1 === count($a['articles']) && 'atlas-write-test-article' === $a['articles'][0]['alias'] && true === $a['articles'][0]['published'] && 'main' === $a['articles'][0]['inColumn']
            && 1 === count($a['articles'][0]['elements']) && 'text' === $el['type'] && ['unit' => 'h2', 'value' => 'Atlas write test'] === $el['headline']
            && '<p>Atlas write test. Safe to remove.</p>' === $el['text'] && false === $el['invisible'], [$st, $a]);
        [$code, $out] = $run('create');
        check("$T create again: a no-op printing the same id", 0 === $code && "$id\n" === $out && $pagesBefore + 1 === (int) $s->db->fetchOne('SELECT COUNT(*) FROM tl_page'), [$code, $out]);

        // The smoke test's own round trip on the page, then remove clears its redirects too.
        put($s, $id, ['alias' => 'atlas-write-test-2']);
        put($s, $id, ['alias' => 'atlas-write-test']);
        check("$T the smoke test round trip left redirects for the page", 2 === (int) $s->db->fetchOne('SELECT COUNT(*) FROM tl_atlas_redirect WHERE page_id = ?', [$id]));
        $s->db->insert('tl_page', ['pid' => $id, 'alias' => 'atlas-write-test/child', 'title' => 'child']);
        [$code, $out, $err] = $run('remove');
        check("$T remove refuses a test page with a child page, nothing removed", 1 === $code && '' === $out && str_contains($err, 'child page') && false !== $s->db->fetchOne('SELECT id FROM tl_page WHERE id = ?', [$id]), [$code, $out, $err]);
        $s->db->executeStatement('DELETE FROM tl_page WHERE pid = ?', [$id]);
        [$code, $out] = $run('remove');
        check("$T remove: prints removed <id>; the page, its article, its element and its redirects are gone",
            0 === $code && "removed $id\n" === $out && false === $s->db->fetchOne('SELECT id FROM tl_page WHERE id = ?', [$id])
            && 0 === (int) $s->db->fetchOne('SELECT COUNT(*) FROM tl_article WHERE pid = ?', [$id]) && 0 === (int) $s->db->fetchOne("SELECT COUNT(*) FROM tl_content WHERE text LIKE '%Safe to remove%'")
            && 0 === (int) $s->db->fetchOne('SELECT COUNT(*) FROM tl_atlas_redirect WHERE page_id = ?', [$id]), [$code, $out]);
        [$code, $out] = $run('remove');
        check("$T remove again: prints none", 0 === $code && "none\n" === $out, [$code, $out]);

        // The alias taken by a different page under the first root: create fails, nothing on stdout.
        $s->db->insert('tl_page', ['pid' => 15, 'alias' => 'atlas-write-test', 'title' => 'Someone else']);
        [$code, $out, $err] = $run('create');
        check("$T create fails clearly when another page has the alias", 1 === $code && '' === $out && str_contains($err, 'already has the alias'), [$code, $out, $err]);
        [$code, $out] = $run('remove');
        check("$T remove leaves a page with the alias but another title alone: none", 0 === $code && "none\n" === $out && false !== $s->db->fetchOne("SELECT id FROM tl_page WHERE title = 'Someone else'"), [$code, $out]);
        [$code, , $err] = $run('rename');
        check("$T an unknown action is refused", 2 === $code && '' !== $err, [$code, $err]);
        $cleanups[] = $s;
    }

    // url-rewrite site: remove clears the Atlas rules for the test page.
    $s = site('5', 'url_rewrite');
    $cmd = new TestPageCommand($s->db, $s->writer, $s->store);
    $o = new TwoStreams();
    $cmd->run(new ArrayInput(['action' => 'create']), $o);
    $id = (int) trim($o->fetch());
    put($s, $id, ['alias' => 'atlas-write-test-2']);
    $s->db->insert('tl_url_rewrite', ['name' => 'by hand', 'requestPath' => '/keep.html', 'responseUri' => '/about.html']);
    $o = new TwoStreams();
    $cmd->run(new ArrayInput(['action' => 'remove']), $o);
    $out = $o->fetch();
    check('[test-page url_rewrite] a test page left under another alias is not found (title AND alias): none', "none\n" === $out, $out);
    put($s, $id, ['alias' => 'atlas-write-test']);
    foreach (RedirectStore::ROUTER_CACHE_FILES as $f) { file_put_contents($s->cacheDir."/$f", '<?php return [];'); }
    $o = new TwoStreams();
    $cmd->run(new ArrayInput(['action' => 'remove']), $o);
    $out = $o->fetch();
    $left = $s->db->fetchFirstColumn('SELECT name FROM tl_url_rewrite ORDER BY id');
    check('[test-page url_rewrite] remove deletes the Atlas rules for the test page, keeps a hand-made rule, clears the router cache',
        "removed $id\n" === $out && ['by hand'] === $left && !is_file($s->cacheDir.'/url_matching_routes.php'), [$out, $left]);
    $cleanups[] = $s;

    // =========================================================================================================================================
    // The list answer advertises the new capabilities.
    // =========================================================================================================================================
    check('bundle_version 0.10.0 with pages_alias_write, pages_redirects, pages_content_read, pages_content_write, pages_versions',
        '0.10.0' === ImageInventory::BUNDLE_VERSION && [] === array_diff(['pages_alias_write', 'pages_redirects', 'pages_content_read', 'pages_content_write', 'pages_versions'], ImageInventory::CAPABILITIES));
    check('no token is 401 on the write routes', 401 === (new PagesController($s->writer, hash('sha256', 'tok')))->update(Request::create('/atlas-api/pages/15', 'POST', [], [], [], [], '{"alias":"x"}'), 15)->getStatusCode()
        && 401 === $s->controller->contentWrite(Request::create('/atlas-api/pages/15/content', 'POST'), 15)->getStatusCode() && 401 === $s->controller->content(Request::create('/atlas-api/pages/15/content'), 15)->getStatusCode());

    foreach ($GLOBALS['cache_dirs'] ?? [] as $dir) {
        foreach (glob("$dir/*") ?: [] as $f) { unlink($f); }
        rmdir($dir);
    }

    echo $fails ? "\n$passes passed, $fails FAILED\n" : "\nALL PASSED ($passes)\n";
    exit($fails ? 1 : 0);
}
