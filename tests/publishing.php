<?php

declare(strict_types=1);

namespace Lab;

use DomainException;
use LogicException;
use PDO;
use PDOException;
use RuntimeException;

use function Publishing\drain;
use function Publishing\stageRename;

require __DIR__ . '/Store.php';
require __DIR__ . '/../example/Publishing.php';

Store::run($argv[1] ?? null, static function (Store $store): void {
    $db = $store->connect();
    $reader = $store->connect();
    $db->exec(file_get_contents(__DIR__ . '/../example/schema.sql'));
    $db->exec("INSERT INTO pages VALUES (1, 'a', 1), (2, 'taken', 1)");
    $report = static fn (string $name) => printf("PASS  %s  %s\n", $store->label(), $name);
    $state = static fn () => $reader->query(
        'SELECT slug, revision, (SELECT COUNT(*) FROM edits),
          (SELECT COUNT(*) FROM outbox WHERE sent = 0) FROM pages WHERE id = 1'
    )->fetch(PDO::FETCH_NUM);
    $before = ['a', 1, 0, 0];
    $after = ['b', 2, 1, 2];
    $edit = static fn () => stageRename($db, '42', 1, 1, 'b');

    raises(LogicException::class, $edit);
    $db->beginTransaction();
    same(true, $edit());
    raises(LogicException::class, static fn () => drain($db, static fn () => null));
    same($before, $state());
    same([], drain($reader, static fn () => throw new RuntimeException('Too early.')));
    $db->rollBack();
    same($before, $state());
    $report('no premature delivery, rollback removes the receipt and both effects');

    $db->beginTransaction();
    raises(PDOException::class, static fn () => stageRename($db, '42', 1, 1, 'taken'));
    $db->rollBack();
    same($before, $state());
    $report('a conflicting slug cannot masquerade as a duplicate request');

    $db->beginTransaction();
    same(true, $edit());
    $db->commit();
    same($after, $state());
    $db->beginTransaction();
    same(false, $edit());
    $db->commit();
    same($after, $state());
    $report('the same request survives a lost application reply without a second edit');

    foreach ([['42', 1, 1, 'c'], ['42', 2, 1, 'b'], ['42', 1, 2, 'b'], ['43', 1, 1, 'c']] as $args) {
        $db->beginTransaction();
        raises(DomainException::class, static fn () => stageRename($db, ...$args));
        $db->rollBack();
        same($after, $state());
    }
    $report('reject changed input on replay and a stale revision on a different request');

    $db->beginTransaction();
    $db->exec('SAVEPOINT child');
    same(true, stageRename($db, '43', 1, 2, 'c'));
    $db->exec('ROLLBACK TO SAVEPOINT child');
    $db->exec('RELEASE SAVEPOINT child');
    $db->commit();
    same($after, $state());
    $report('a discarded child contributes no request or effect');

    $sent = [];
    $calls = [];
    $deliver = static function (string $id, string $destination, array $items) use (&$sent, &$calls): void {
        $calls[] = $id;
        $sent[$id] ??= $items; // This test sink deduplicates by stable event ID.
        if ($destination === 'cache' && count($calls) === 1) {
            throw new RuntimeException('Cache invalidated, acknowledgment lost.');
        }
    };
    $errors = drain($reader, $deliver);
    same(['cache/42'], array_keys($errors));
    same(['b', 2, 1, 1], $state());
    same(['cache/42' => ['page:1', 'slug:a', 'slug:b'], 'index/42' => ['/pages/a', '/pages/b']], $sent);
    same([], drain($reader, $deliver));
    same([], drain($reader, $deliver));
    same(['cache/42', 'index/42', 'cache/42'], $calls);
    same(['b', 2, 1, 0], $state());
    $report('one sink can fail after acting, the other completes, retry uses the same ID');

    $db->beginTransaction();
    same(true, stageRename($db, '43', 1, 2, 'c'));
    $db->commit();
    $db->beginTransaction();
    same(false, $edit());
    $db->commit();
    same(['c', 3, 2, 2], $state());
    same([], drain($reader, $deliver));
    same(['/pages/b', '/pages/c'], $sent['index/43']);
    $report('a delayed retry cannot undo a newer page revision');
});
