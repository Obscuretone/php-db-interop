<?php

declare(strict_types=1);

use Cake\Database\Connection as CakeConnection;
use Illuminate\Database\SQLiteConnection;

require __DIR__ . '/FrameworkFixtures.php';

final class HookFailed extends RuntimeException
{
}

$scenarios = [
    'idle, rollback, and nested commit' => static function ($db, $other, $trace, $record): void {
        $db->afterCommit($record('idle'));
        check(['idle'], $trace->getArrayCopy());

        begin($db);
        $db->afterCommit($record('discard'));
        $db->rollBack();
        check(['idle'], $trace->getArrayCopy());

        begin($db);
        begin($db);
        $db->afterCommit($record('nested'));
        $db->commit();
        check(['idle'], $trace->getArrayCopy());
        $db->commit();
        check(['idle', 'nested'], $trace->getArrayCopy());
    },
    'rollback to savepoint discards rows, hook behavior differs' => static function ($db, $other, $trace, $record): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        begin($db);
        write($db, 'INSERT INTO orders VALUES (1)');
        $db->afterCommit($record('order 1'));
        begin($db);
        write($db, 'INSERT INTO orders VALUES (2)');
        $db->afterCommit($record('order 2'));
        $db->rollBack();
        check([], $trace->getArrayCopy());
        $db->commit();

        check(1, countRows($other, 'SELECT COUNT(*) AS total FROM orders'));
        check(0, countRows($other, 'SELECT COUNT(*) AS total FROM orders WHERE id = 2'));
        // CakePHP 5.4.5 keeps the callback from the rolled-back savepoint.
        check($db instanceof CakeConnection ? ['order 1', 'order 2'] : ['order 1'], $trace->getArrayCopy());
    },
    'independent transactions, hook requested on connection A' => static function ($db, $other, $trace, $record): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        begin($db);
        write($db, 'INSERT INTO orders VALUES (1)');
        begin($other);
        $db->afterCommit($record('connection A'));
        check([], $trace->getArrayCopy());

        $other->commit();
        // Laravel 13.46's shared manager registers against its last pending transaction.
        $afterB = $db instanceof SQLiteConnection ? ['connection A'] : [];
        check($afterB, $trace->getArrayCopy());
        check(0, countRows($other, 'SELECT COUNT(*) AS total FROM orders'));
        $db->rollBack();
        check($afterB, $trace->getArrayCopy());
        check(0, countRows($other, 'SELECT COUNT(*) AS total FROM orders'));
    },
    'hook failure propagates after durable commit and skips its sibling' => static function ($db, $other, $trace, $record): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        begin($db);
        write($db, 'INSERT INTO orders VALUES (1)');
        $db->afterCommit(static function (): void {
            throw new HookFailed('Simulated broker error after commit.');
        });
        $db->afterCommit($record('second hook'));

        try {
            $db->commit();
            throw new RuntimeException('Expected the failing callback to throw.');
        } catch (HookFailed) {
            check(1, countRows($other, 'SELECT COUNT(*) AS total FROM orders'));
        }
        check([], $trace->getArrayCopy());

        begin($db);
        $db->afterCommit($record('next transaction'));
        $db->commit();
        check(['next transaction'], $trace->getArrayCopy());
    },
    'failed deferred COMMIT, driver cleanup, then new commit' => static function ($db, $other, $trace, $record): void {
        write($db, 'PRAGMA foreign_keys = ON');
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        write($db, 'CREATE TABLE outbox (order_id INTEGER REFERENCES orders(id) DEFERRABLE INITIALLY DEFERRED)');
        $work = static function () use ($db, $record): void {
            write($db, 'INSERT INTO outbox VALUES (17)');
            $db->afterCommit($record('failed attempt'));
        };
        try {
            if ($db instanceof CakeConnection) {
                $db->transactional($work);
            } else {
                $db->transaction($work);
            }
            throw new RuntimeException('Expected COMMIT to reject the deferred foreign key.');
        } catch (PDOException $error) {
            check(true, str_contains($error->getMessage(), 'FOREIGN KEY constraint failed'));
        }
        check([], $trace->getArrayCopy());

        // The failed COMMIT leaves SQLite's transaction active. Both frameworks have
        // already reset their local state in these paths, so roll back the driver
        // explicitly in this throwaway fixture before testing reuse.
        check(1, countRows($db, 'SELECT COUNT(*) AS total FROM outbox'));
        check(0, countRows($other, 'SELECT COUNT(*) AS total FROM outbox'));
        $db->rollBack();
        check(1, countRows($db, 'SELECT COUNT(*) AS total FROM outbox'));
        write($db, 'ROLLBACK');
        check(0, countRows($db, 'SELECT COUNT(*) AS total FROM outbox'));

        begin($db);
        write($db, 'INSERT INTO orders VALUES (18)');
        $db->afterCommit($record('successful later attempt'));
        $db->commit();
        check(
            $db instanceof CakeConnection
                ? ['failed attempt', 'successful later attempt']
                : ['successful later attempt'],
            $trace->getArrayCopy(),
        );
    },
];

foreach (['Laravel', 'CakePHP'] as $framework) {
    foreach ($scenarios as $name => $scenario) {
        $trace = new ArrayObject();
        $record = static fn (string $event): Closure => static fn () => $trace->append($event);
        withConnections($framework, static fn ($db, $other) => $scenario($db, $other, $trace, $record));
        printf("PASS  %-7s  %s  %s\n", $framework, $name, json_encode($trace->getArrayCopy()));
    }
}

withConnections('Laravel', static function (SQLiteConnection $db, SQLiteConnection $reader): void {
    // Use a native read transaction to block COMMIT without adding a record to Laravel's shared manager.
    write($db, 'PRAGMA journal_mode = DELETE');
    write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
    $reader->getPdo()->beginTransaction();
    check(0, countRows($reader, 'SELECT COUNT(*) AS total FROM orders'));

    $attempt = 0;
    $ran = [];
    $db->transaction(static function () use ($db, $reader, &$attempt, &$ran): void {
        $attempt++;
        if ($attempt === 2) {
            $reader->getPdo()->rollBack();
        }
        $db->statement('INSERT INTO orders VALUES (?)', [$attempt]);
        $db->afterCommit(static function () use (&$ran, $attempt): void {
            $ran[] = $attempt;
        });
    }, attempts: 2);

    check(2, $attempt);
    check([2], $ran);
    check(0, countRows($reader, 'SELECT COUNT(*) AS total FROM orders WHERE id = 1'));
    check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM orders WHERE id = 2'));
    echo "PASS  Laravel  commit blocked by a reader retries and fires only the successful attempt's hook\n";
});
