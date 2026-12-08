<?php
// Shared stand-ins for the page tests (moved out of pages_write_sqlite.php unchanged, v0.11): libraries only where the vendor lacks them, and a stand-in Contao
// (framework, models, Controller, Versions) over the same SQLite tables. Required by pages_write_sqlite.php and pages_faq_sqlite.php.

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
    class FaqModel extends Model { protected static string $strTable = 'tl_faq'; }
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

