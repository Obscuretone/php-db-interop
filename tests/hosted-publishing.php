<?php

declare(strict_types=1);

namespace Lab;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DoctrineDuplicate;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\UniqueConstraintViolationException as LaravelDuplicate;
use PDO;

use function Publishing\drain;
use function Publishing\recordEffects;

require __DIR__ . '/OrmWriters.php';
require __DIR__ . '/../example/Publishing.php';

// Run the same real ORM edit with the direct indexing observer disabled.
// Only the owner sees the connection. Both outbox rows use its current transaction.
function hostedPublishing(Store $store, string $driver): void
{
    $reader = $store->connect();
    $reader->exec(file_get_contents(__DIR__ . '/../example/schema.sql'));
    $reader->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, slug TEXT NOT NULL)');
    $reader->exec("INSERT INTO posts VALUES (1, 'draft')");
    $manager = new DatabaseTransactionsManager();
    $eloquent = $driver === 'Eloquent';
    [$db, $rename] = $eloquent
        ? eloquentWriter($store, $manager, null)
        : doctrineWriter($store, $driver, null);
    $insert = static function (string $table, array $row) use ($db): void {
        if ($db instanceof Connection) {
            same(1, $db->insert($table, $row));
        } else {
            same(true, $db->table($table)->insert($row));
        }
    };
    $edit = static function () use ($rename, $insert): void {
        [$id, $old, $new] = $rename();
        $insert('edits', ['request_id' => '42', 'page_id' => $id, 'base_revision' => 1, 'new_slug' => $new]);
        recordEffects($id, $old, $new, static function (string $destination, string $payload) use ($insert): void {
            $insert('outbox', ['request_id' => '42', 'destination' => $destination, 'payload' => $payload]);
        });
    };
    $state = static fn () => $reader->query(
        'SELECT slug, (SELECT COUNT(*) FROM edits), (SELECT COUNT(*) FROM outbox WHERE sent = 0) FROM posts WHERE id = 1'
    )->fetch(PDO::FETCH_NUM);
    $original = ['draft', 0, 0];

    $cases = ['commit', 'rollback', 'savepoint rollback', 'caught directly', 'isolated duplicate'];
    if ($eloquent) {
        $cases[] = 'other connection commits first';
    }
    foreach ($cases as $case) {
        $reader->exec("DELETE FROM outbox; DELETE FROM edits; UPDATE posts SET slug = 'draft'");
        $db->beginTransaction();
        if ($case === 'savepoint rollback') {
            $db->beginTransaction();
        }
        if ($case === 'other connection commits first') {
            $other = eloquentConnection($store, 'other', $manager);
            $other->beginTransaction();
        }
        $edit();
        if ($case === 'other connection commits first') {
            $other->commit();
        }
        same($original, $state());
        if ($case === 'savepoint rollback') {
            $db->rollBack();
        }
        if ($case === 'caught directly' || $case === 'isolated duplicate') {
            $duplicate = static fn () => $insert('posts', ['id' => 1, 'slug' => 'duplicate']);
            $savepoint = static fn () => $eloquent ? $db->transaction($duplicate) : $db->transactional($duplicate);
            raises($eloquent ? LaravelDuplicate::class : DoctrineDuplicate::class,
                $case === 'caught directly' ? $duplicate : $savepoint);
        }

        in_array($case, ['rollback', 'other connection commits first'], true) ? $db->rollBack() : $db->commit();
        $committed = $case === 'commit' || $case === 'isolated duplicate'
            || ($case === 'caught directly' && $store->socket === null);
        same($committed ? ['published', 1, 2] : $original, $state());

        $sent = [];
        $sink = static function (string $id, string $destination, array $payload) use (&$sent): void {
            $sent[$id] = $payload;
        };
        same([], drain($reader, $sink));
        same($committed ? [
            'cache/42' => ['page:1', 'slug:draft', 'slug:published'],
            'index/42' => ['/pages/draft', '/pages/published'],
        ] : [], $sent);
        printf("PASS  %s %s outbox  %s, delivered=%d\n", $store->label(), $driver, $case, count($sent));
    }
}

$socket = $argv[1] ?? null;
foreach ($socket === null ? ['pdo_sqlite', 'Eloquent'] : ['pdo_pgsql', 'pgsql', 'Eloquent'] as $driver) {
    Store::run($socket, static fn (Store $store) => hostedPublishing($store, $driver));
}
