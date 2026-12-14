<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use Doctrine\DBAL\Exception as DbalException;
use Illuminate\Database\DatabaseTransactionsManager;
use PDO;
use PDOException;
use Throwable;
use function Publishing\stageRename;

require __DIR__ . '/OrmWriters.php';
require __DIR__ . '/../example/Publishing.php';

require __DIR__ . '/CommitFault.php';

function driverFaultAtCommit(Store $store, string $cut, Closure $prepare): Throwable
{
    $exception = faultAtCommit($store, $cut, $prepare);
    if (!$exception instanceof PDOException && !$exception instanceof DbalException) {
        throw $exception;
    }
    return $exception;
}

$socket = $argv[1] ?? '';
checkSocket($socket);
foreach (['before', 'after'] as $cut) {
    Store::run($socket, static function (Store $store) use ($cut): void {
        $reader = $store->connect();
        $reader->exec(file_get_contents(__DIR__ . '/../example/schema.sql'));
        $reader->exec("INSERT INTO pages VALUES (1, 'draft', 1)");
        $observe = static fn () => $reader->query(
            'SELECT slug, revision, (SELECT COUNT(*) FROM edits), (SELECT COUNT(*) FROM outbox)
             FROM pages WHERE id = 1'
        )->fetch(PDO::FETCH_NUM);
        $error = driverFaultAtCommit($store, $cut, static function (Store $link): array {
            $db = $link->connect();
            $pid = (int) $db->query('SELECT pg_backend_pid()')->fetchColumn();
            $db->beginTransaction();
            same(true, stageRename($db, 'edit-42', 1, 1, 'published'));
            return [$pid, $db->commit(...)];
        });
        $survived = ['published', 2, 1, 2];
        $observed = $observe();
        same($cut === 'before' ? ['draft', 1, 0, 0] : $survived, $observed);

        // Same recovery in both cases. Only the test assertion knows the fault.
        $retry = $store->connect();
        $retry->beginTransaction();
        $fresh = stageRename($retry, 'edit-42', 1, 1, 'published');
        $retry->commit();
        same($cut === 'before', $fresh);
        same($survived, $observe());
        printf("PASS  PostgreSQL  socket cut %s server commit, PDO threw %s, reader saw %s, replay left one edit and two effects\n",
            $cut, $error->getCode(), $observed[0]);
    });

    foreach (['pdo_pgsql', 'pgsql', 'Eloquent'] as $host) {
        Store::run($socket, static function (Store $store) use ($cut, $host): void {
            $reader = $store->connect();
            $reader->exec("CREATE TABLE posts (id INTEGER PRIMARY KEY, slug TEXT NOT NULL); INSERT INTO posts VALUES (1, 'draft')");
            $events = [];
            $collect = static function (array $urls) use (&$events): void {
                $events[] = $urls;
            };
            $prepare = static function (Store $link) use ($host, $collect): array {
                [$db, $rename] = $host === 'Eloquent'
                    ? eloquentWriter($link, new DatabaseTransactionsManager(), $collect)
                    : doctrineWriter($link, $host, $collect);
                $pid = $host === 'Eloquent'
                    ? $db->scalar('SELECT pg_backend_pid()')
                    : $db->fetchOne('SELECT pg_backend_pid()');
                $db->beginTransaction();
                $rename();
                return [(int) $pid, $db->commit(...)];
            };
            driverFaultAtCommit($store, $cut, $prepare);
            $slug = $reader->query('SELECT slug FROM posts')->fetchColumn();
            same($cut === 'before' ? 'draft' : 'published', $slug);
            same([], $events);
            printf("PASS  PostgreSQL %s  cut %s commit, reader saw %s, no in-memory URL batch\n", $host, $cut, $slug);
        });
    }
}
