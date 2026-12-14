<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('Expected %s, got %s', json_encode($expected), json_encode($actual)));
    }
}

function raises(string $type, Closure $call): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $type) {
            return $e;
        }
        throw $e;
    }
    throw new RuntimeException("Expected $type.");
}

function checkSocket(string $path): void
{
    if (!preg_match('~^/tmp/phpdb-pg\.[a-zA-Z0-9]+$~D', $path)
        || !is_file($path . '/data/postmaster.pid') || !is_file($path . '/.fixture')) {
        throw new LogicException('Use the disposable PostgreSQL launcher.');
    }
}

/** Each test group gets a new SQLite file or a fresh database in our private cluster. */
final readonly class Store
{
    private function __construct(
        public string $dsn,
        public string $database,
        public ?string $socket,
    ) {
    }

    public static function run(?string $socket, Closure $body): void
    {
        if ($socket !== null) {
            checkSocket($socket);
            $prefix = "pgsql:host=$socket;port=55432;dbname=";
            $admin = new PDO($prefix . 'postgres', 'phpdb_fixture');
            $name = 'lab_' . bin2hex(random_bytes(6));
            $admin->exec("CREATE DATABASE $name");
            $body(new self($prefix . $name, $name, $socket));
            // The launcher removes this entire cluster even when a check fails.
            return;
        }

        $path = tempnam(sys_get_temp_dir(), 'pub-');
        if ($path === false) {
            throw new RuntimeException('Could not create temporary database.');
        }
        try {
            $body(new self("sqlite:$path", $path, null));
        } finally {
            unlink($path);
        }
    }

    public function connect(): PDO
    {
        $pdo = new PDO($this->dsn, $this->socket === null ? null : 'phpdb_fixture');
        if ($this->socket === null) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        return $pdo;
    }

    public function dbal(string $driver): array
    {
        return $this->socket === null
            ? ['driver' => 'pdo_sqlite', 'path' => $this->database]
            : ['driver' => $driver, 'host' => $this->socket, 'port' => 55432,
                'dbname' => $this->database, 'user' => 'phpdb_fixture'];
    }

    public function label(): string
    {
        return $this->socket === null ? 'SQLite' : 'PostgreSQL';
    }

    public function throughTestLink(): self
    {
        checkSocket($this->socket ?? '');
        $link = $this->socket . '/link';
        return new self("pgsql:host=$link;port=55432;dbname=$this->database;connect_timeout=5", $this->database, $link);
    }
}
