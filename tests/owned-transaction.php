<?php

declare(strict_types=1);

use Cake\Database\Connection as CakeConnection;

require __DIR__ . '/FrameworkFixtures.php';
require __DIR__ . '/OwnedTransaction.php';

final class CheckoutRejected extends RuntimeException
{
}

final class NotificationFailed extends RuntimeException
{
}

function failsWith(string $type, Closure $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return $error;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $type.");
}

// This library operation can accept the same callable type from either host.
function notifyOnOrderCommit(Closure $register, Closure $send, int $orderId): void
{
    $register(static fn () => $send($orderId));
}

$cases = [
    'nested rollback discards its hook and a released savepoint waits for root commit' => static function ($db, $reader): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $runner = new OwnedTransaction($db);
        $sent = new ArrayObject();
        $send = static function (int $id) use ($reader, $sent): void {
            check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM orders WHERE id = ' . $id));
            $sent->append($id);
        };

        $outcome = $runner->run(static function (Closure $register) use ($db, $runner, $sent, $send): string {
            write($db, 'INSERT INTO orders VALUES (1)');
            notifyOnOrderCommit($register, $send, 1);
            failsWith(CheckoutRejected::class, static fn () => $runner->savepoint(
                static function (Closure $inner) use ($db, $register, $send): void {
                    write($db, 'INSERT INTO orders VALUES (2)');
                    failsWith(LogicException::class, static fn () => notifyOnOrderCommit($register, $send, 2));
                    notifyOnOrderCommit($inner, $send, 2);
                    throw new CheckoutRejected('Rejected inner checkout.');
                },
            ));

            $retained = $runner->savepoint(static function (Closure $inner) use ($db, $send): Closure {
                write($db, 'INSERT INTO orders VALUES (3)');
                notifyOnOrderCommit($inner, $send, 3);
                return $inner;
            });
            failsWith(LogicException::class, static fn () => notifyOnOrderCommit($retained, $send, 3));
            check([], $sent->getArrayCopy());
            return 'committed';
        });
        check(['value' => 'committed', 'callbackErrors' => []], $outcome);
        check([1, 3], $sent->getArrayCopy());
        check(0, countRows($reader, 'SELECT COUNT(*) AS total FROM orders WHERE id = 2'));
    },
    'a failed work attempt cannot leave a notification in the next transaction' => static function ($db, $reader): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $runner = new OwnedTransaction($db);
        $sent = new ArrayObject();
        $send = static fn (int $id) => $sent->append($id);
        failsWith(CheckoutRejected::class, static fn () => $runner->run(
            static function (Closure $register) use ($db, $send): void {
                write($db, 'INSERT INTO orders VALUES (1)');
                notifyOnOrderCommit($register, $send, 1);
                throw new CheckoutRejected('Rejected checkout.');
            },
        ));
        check(0, countRows($reader, 'SELECT COUNT(*) AS total FROM orders'));
        $runner->run(static function (Closure $register) use ($db, $send): void {
            write($db, 'INSERT INTO orders VALUES (2)');
            notifyOnOrderCommit($register, $send, 2);
        });
        check([2], $sent->getArrayCopy());
    },
    'a foreign root is rejected, including one opened beneath the framework' => static function ($db, $reader): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $runner = new OwnedTransaction($db);
        $unexpected = static fn () => throw new RuntimeException('The runner entered foreign work.');
        begin($db);
        write($db, 'INSERT INTO orders VALUES (1)');
        failsWith(LogicException::class, static fn () => $runner->run($unexpected));
        $db->commit();
        check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM orders'));

        $native = $db instanceof CakeConnection ? $db->getWriteDriver() : $db->getPdo();
        $native->beginTransaction();
        write($db, 'INSERT INTO orders VALUES (2)');
        failsWith(LogicException::class, static fn () => $runner->run($unexpected));
        if ($db instanceof CakeConnection) {
            $native->rollbackTransaction();
        } else {
            $native->rollBack();
        }
        check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM orders'));
    },
    'another connection commits without firing the first connection hook' => static function ($db, $other): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $a = new OwnedTransaction($db);
        $b = new OwnedTransaction($other);
        $sent = new ArrayObject();
        $send = static fn (int $id) => $sent->append($id);
        failsWith(CheckoutRejected::class, static fn () => $a->run(
            static function (Closure $registerA) use ($db, $b, $sent, $send): void {
                write($db, 'INSERT INTO orders VALUES (1)');
                $b->run(static function (Closure $registerB) use ($registerA, $send): void {
                    // Register while B is the most recent transaction, but explicitly on A.
                    notifyOnOrderCommit($registerA, $send, 1);
                    notifyOnOrderCommit($registerB, $send, 2);
                });
                check([2], $sent->getArrayCopy());
                throw new CheckoutRejected('Connection A cancelled checkout.');
            },
        ));
        check([2], $sent->getArrayCopy());
        check(0, countRows($other, 'SELECT COUNT(*) AS total FROM orders'));
    },
    'the host reports callback failure separately and still tries the next callback' => static function ($db, $reader): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        $runner = new OwnedTransaction($db);
        $sent = new ArrayObject();
        $outcome = $runner->run(static function (Closure $register) use ($db, $sent): int {
            write($db, 'INSERT INTO orders VALUES (1)');
            $register(static fn () => throw new NotificationFailed('Broker refused the notification.'));
            notifyOnOrderCommit($register, static fn (int $id) => $sent->append($id), 1);
            return 1;
        });
        check(1, $outcome['value']);
        check([NotificationFailed::class], array_map(get_class(...), $outcome['callbackErrors']));
        check([1], $sent->getArrayCopy());
        check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM orders'));
    },
    'a rejected database COMMIT quarantines the runner and sends nothing' => static function ($db, $reader): void {
        write($db, 'PRAGMA foreign_keys = ON');
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        write($db, 'CREATE TABLE outbox (order_id INTEGER REFERENCES orders(id) DEFERRABLE INITIALLY DEFERRED)');
        $runner = new OwnedTransaction($db);
        $sent = new ArrayObject();
        $error = failsWith(CommitUnconfirmed::class, static fn () => $runner->run(
            static function (Closure $register) use ($db, $sent): void {
                write($db, 'INSERT INTO outbox VALUES (1)');
                notifyOnOrderCommit($register, static fn (int $id) => $sent->append($id), 1);
            },
        ));
        check(true, str_contains($error->getPrevious()->getMessage(), 'FOREIGN KEY constraint failed'));
        check([], $sent->getArrayCopy());
        check(0, countRows($reader, 'SELECT COUNT(*) AS total FROM outbox'));
        check(1, countRows($db, 'SELECT COUNT(*) AS total FROM outbox'));
        failsWith(LogicException::class, static fn () => $runner->run(static fn () => null));
    },
    'a framework listener can throw from COMMIT after the row is durable' => static function ($db, $reader): void {
        write($db, 'CREATE TABLE orders (id INTEGER PRIMARY KEY)');
        write($db, 'CREATE TABLE outbox (order_id INTEGER PRIMARY KEY REFERENCES orders(id))');
        $runner = new OwnedTransaction($db);
        $sent = new ArrayObject();
        $error = failsWith(CommitUnconfirmed::class, static fn () => $runner->run(
            static function (Closure $register) use ($db, $sent): void {
                write($db, 'INSERT INTO orders VALUES (1)');
                write($db, 'INSERT INTO outbox VALUES (1)');
                // Model an existing framework listener outside the host's registry.
                $db->afterCommit(static fn () => throw new NotificationFailed('Existing framework hook failed.'));
                notifyOnOrderCommit($register, static fn (int $id) => $sent->append($id), 1);
            },
        ));
        check(NotificationFailed::class, get_class($error->getPrevious()));
        check([], $sent->getArrayCopy());
        check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM orders'));
        check(1, countRows($reader, 'SELECT COUNT(*) AS total FROM outbox WHERE order_id = 1'));
        failsWith(LogicException::class, static fn () => $runner->run(static fn () => null));
    },
];

foreach (['Laravel', 'CakePHP'] as $framework) {
    foreach ($cases as $name => $case) {
        withConnections($framework, $case);
        printf("PASS  %-7s  %s\n", $framework, $name);
    }
}
