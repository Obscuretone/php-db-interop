<?php

declare(strict_types=1);

namespace Lab;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException as DoctrineDuplicate;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException as LaravelDuplicate;

require __DIR__ . '/OrmWriters.php';

function indexing(Store $store, string $driver): void
{
    $reader = $store->connect();
    $reader->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, slug TEXT NOT NULL)');
    $reader->exec("INSERT INTO posts VALUES (1, 'draft')");
    $slug = static fn () => $reader->query('SELECT slug FROM posts WHERE id = 1')->fetchColumn();
    $events = [];
    $collect = static function (array $urls) use (&$events, $slug): void {
        $events[] = [$urls, $slug()]; // Separate session at the exact time of handoff.
    };
    $urls = ['https://example.test/pages/draft', 'https://example.test/pages/published'];
    $eloquent = $driver === 'Eloquent';
    $manager = new DatabaseTransactionsManager();
    [$db, $rename] = $eloquent
        ? eloquentWriter($store, $manager, $collect)
        : doctrineWriter($store, $driver, $collect);
    $name = $store->label() . ' ' . ($eloquent ? $driver : 'Doctrine/' . $driver);
    $reset = static function () use ($reader, &$events): void {
        $reader->exec("UPDATE posts SET slug = 'draft' WHERE id = 1");
        $events = [];
    };
    $report = static fn (string $case) => printf("PASS  %s  %s\n", $name, $case);

    foreach (['commit', 'rollback', 'discard child', 'release then rollback'] as $case) {
        $reset();
        $db->beginTransaction();
        $nested = in_array($case, ['discard child', 'release then rollback'], true);
        if ($nested) {
            $db->beginTransaction();
        }
        $rename();
        same('draft', $slug());
        same([], $events);
        if ($nested) {
            $case === 'discard child' ? $db->rollBack() : $db->commit();
            same([], $events);
        }
        in_array($case, ['commit', 'discard child'], true) ? $db->commit() : $db->rollBack();
        same($case === 'commit' ? 'published' : 'draft', $slug());
        same($case === 'commit' ? [[$urls, 'published']] : [], $events);
        $report("rename, $case");
    }

    $duplicate = static function () use ($db, $eloquent): void {
        $sql = "INSERT INTO posts VALUES (1, 'duplicate')";
        $eloquent ? $db->insert($sql) : $db->executeStatement($sql);
    };
    foreach (['caught directly', 'savepoint', 'targeted conflict'] as $case) {
        $reset();
        $db->beginTransaction();
        $rename();
        if ($case === 'targeted conflict') {
            $sql = "INSERT INTO posts VALUES (1, 'duplicate') ON CONFLICT (id) DO NOTHING";
            $eloquent ? $db->insert($sql) : $db->executeStatement($sql);
        } else {
            $isolated = static fn () => $eloquent ? $db->transaction($duplicate) : $db->transactional($duplicate);
            raises($eloquent ? LaravelDuplicate::class : DoctrineDuplicate::class,
                $case === 'savepoint' ? $isolated : $duplicate);
        }
        same([], $events);
        $db->commit();
        $expected = $case === 'caught directly' && $store->socket !== null ? 'draft' : 'published';
        same($expected, $slug());
        same([[$urls, $expected]], $events);
        $report("$case, collector got both URLs, reader saw $expected");
    }

    if (!$eloquent) {
        $db->close();
        return;
    }

    // A changes the page while B is the newest transaction in the manager.
    foreach (['shared manager', 'separate managers'] as $case) {
        $reset();
        $b = eloquentConnection($store, 'other', $case === 'shared manager' ? $manager : new DatabaseTransactionsManager());
        $db->beginTransaction();
        $b->beginTransaction();
        $rename();
        same([], $events);
        $b->commit();
        same($case === 'shared manager' ? [[$urls, 'draft']] : [], $events);
        $db->rollBack();
        same('draft', $slug());
        same($case === 'shared manager' ? [[$urls, 'draft']] : [], $events);
        $report("$case, B committed and A rolled back, batches=" . count($events));
    }

    $reset();
    [$unmanaged, $edit] = eloquentWriter($store, null, $collect);
    $unmanaged->beginTransaction();
    $edit();
    same([[$urls, 'draft']], $events);
    $unmanaged->rollBack();
    same('draft', $slug());
    $report('no transaction manager, fallback delivered before rollback');
    Model::unsetConnectionResolver();
    Model::unsetEventDispatcher();
}

$socket = $argv[1] ?? null;
foreach ($socket === null ? ['pdo_sqlite', 'Eloquent'] : ['pdo_pgsql', 'pgsql', 'Eloquent'] as $driver) {
    Store::run($socket, static fn (Store $store) => indexing($store, $driver));
}
