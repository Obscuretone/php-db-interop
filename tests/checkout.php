<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\NoActiveTransaction;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/OrderEvents.php';
require __DIR__ . '/CheckoutDatabase.php';

final class CheckoutRejected extends RuntimeException
{
}

function expectSame(mixed $expected, mixed $actual): void
{
    if ($actual !== $expected) {
        throw new RuntimeException(sprintf(
            "Expected %s\nReceived %s",
            var_export($expected, true),
            var_export($actual, true),
        ));
    }
}

function expectFailure(string $type, Closure $work): Throwable
{
    try {
        $work();
    } catch (Throwable $error) {
        if (!$error instanceof $type) {
            throw $error;
        }
        return $error;
    }

    throw new RuntimeException("Expected $type, but the operation succeeded.");
}

function expectOrdersAndEvents(PDO $observer, OrderPlaced ...$placed): void
{
    $orders = $observer->query('SELECT id, total_cents FROM orders ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $events = $observer->query(
        'SELECT event_id, order_id, event_type, payload FROM outbox ORDER BY order_id',
    )->fetchAll(PDO::FETCH_ASSOC);

    expectSame(array_map(static fn (OrderPlaced $order) => [
        'id' => $order->orderId,
        'total_cents' => $order->totalCents,
    ], $placed), $orders);

    $decoded = array_map(static function (array $row): array {
        $row['payload'] = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
        return $row;
    }, $events);

    expectSame(array_map(static fn (OrderPlaced $order) => [
        'event_id' => $order->eventId,
        'order_id' => $order->orderId,
        'event_type' => 'order.placed',
        'payload' => ['order_id' => $order->orderId, 'total_cents' => $order->totalCents],
    ], $placed), $decoded);
}

function withCheckoutDatabase(string $backend, Closure $scenario): void
{
    $path = tempnam(sys_get_temp_dir(), 'phpdb-checkout-');
    if ($path === false) {
        throw new RuntimeException('Could not create a temporary checkout database.');
    }

    try {
        $observer = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $observer->exec('PRAGMA busy_timeout = 0');
        $observer->exec('PRAGMA foreign_keys = ON');
        $observer->exec('CREATE TABLE orders (
            id TEXT PRIMARY KEY NOT NULL,
            total_cents INTEGER NOT NULL CHECK (total_cents > 0)
        )');
        $observer->exec('CREATE TABLE outbox (
            event_id TEXT PRIMARY KEY NOT NULL,
            order_id TEXT NOT NULL REFERENCES orders(id),
            event_type TEXT NOT NULL,
            payload TEXT NOT NULL,
            UNIQUE (order_id, event_type)
        )');

        $connection = $backend === 'DBAL'
            ? DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path])
            : new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database = new CheckoutDatabase($connection);
        $database->execute('PRAGMA foreign_keys = ON');
        $scenario($database, $observer, $connection);
    } finally {
        unset($database, $connection, $observer);
        unlink($path);
    }
}

$first = new OrderPlaced('evt_068534', 'ORD-10481', 12995);
$second = new OrderPlaced('evt_068535', 'ORD-10482', 5890);
$third = new OrderPlaced('evt_068536', 'ORD-10483', 20740);

$scenarios = [
    'outbox worker sees order and event only after commit' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode) use ($first): void {
            $db->checkout($mode, static function ($outbox) use ($db, $observer, $first): void {
                $db->placeOrder($first);
                publishOrderPlaced($outbox, $first);
                expectOrdersAndEvents($observer);
            });
            expectOrdersAndEvents($observer, $first);
        },
    'rejected checkout rolls back both writes and can be retried' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode) use ($first): void {
            $place = static function ($outbox) use ($db, $first): void {
                $db->placeOrder($first);
                publishOrderPlaced($outbox, $first);
            };
            expectFailure(CheckoutRejected::class, static function () use ($db, $mode, $place): void {
                $db->checkout($mode, static function ($outbox) use ($place): void {
                    $place($outbox);
                    throw new CheckoutRejected('Inventory reservation was rejected.');
                });
            });
            expectOrdersAndEvents($observer);

            $db->checkout($mode, $place);
            expectOrdersAndEvents($observer, $first);
        },
    'duplicate event ID rolls back the new order and keeps the previous one' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode, string $backend) use ($first, $second): void {
            $db->checkout($mode, static function ($outbox) use ($db, $first): void {
                $db->placeOrder($first);
                publishOrderPlaced($outbox, $first);
            });
            $collision = new OrderPlaced($first->eventId, $second->orderId, $second->totalCents);
            $error = expectFailure(
                $backend === 'DBAL' ? UniqueConstraintViolationException::class : PDOException::class,
                static function () use ($db, $mode, $collision): void {
                    $db->checkout($mode, static function ($outbox) use ($db, $collision): void {
                        $db->placeOrder($collision);
                        publishOrderPlaced($outbox, $collision);
                    });
                },
            );
            expectSame(true, str_contains($error->getMessage(), 'UNIQUE constraint failed: outbox.event_id'));
            expectOrdersAndEvents($observer, $first);
        },
    'one failed checkout leaves its batch usable' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode) use ($first, $second, $third): void {
            $db->checkout($mode, static function ($outbox) use ($db, $mode, $first, $second, $third): void {
                $db->placeOrder($first);
                publishOrderPlaced($outbox, $first);
                expectFailure(CheckoutRejected::class, static function () use ($db, $mode, $second): void {
                    $db->checkout($mode, static function ($innerOutbox) use ($db, $second): void {
                        $db->placeOrder($second);
                        publishOrderPlaced($innerOutbox, $second);
                        throw new CheckoutRejected('Inventory reservation was rejected.');
                    });
                });
                $db->placeOrder($third);
                publishOrderPlaced($outbox, $third);
            });
            expectOrdersAndEvents($observer, $first, $third);
        },
    'successful inner checkout waits for the batch and rolls back with it' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode) use ($first): void {
            expectFailure(CheckoutRejected::class, static function () use ($db, $observer, $mode, $first): void {
                $db->checkout($mode, static function () use ($db, $observer, $mode, $first): void {
                    $retained = null;
                    $db->checkout($mode, static function ($innerOutbox) use ($db, $first, &$retained): void {
                        $db->placeOrder($first);
                        publishOrderPlaced($innerOutbox, $first);
                        $retained = $innerOutbox;
                    });
                    expectOrdersAndEvents($observer);
                    expectFailure(ExpiredOutbox::class, static fn () => publishOrderPlaced($retained, $first));
                    throw new CheckoutRejected('The batch was rejected.');
                });
            });
            expectOrdersAndEvents($observer);
        },
    'retained outbox expires after commit and rollback' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode) use ($first, $second): void {
            $committed = null;
            $rolledBack = null;
            $db->checkout($mode, static function ($outbox) use ($db, $first, &$committed): void {
                $db->placeOrder($first);
                publishOrderPlaced($outbox, $first);
                $committed = $outbox;
            });
            expectFailure(CheckoutRejected::class, static function () use ($db, $mode, &$rolledBack): void {
                $db->checkout($mode, static function ($outbox) use (&$rolledBack): void {
                    $rolledBack = $outbox;
                    throw new CheckoutRejected('The checkout was cancelled.');
                });
            });
            // An active transaction alone cannot validate a writer from an older scope.
            $db->checkout($mode, static function ($outbox) use ($db, $second, $committed, $rolledBack): void {
                $db->placeOrder($second);
                foreach ([$committed, $rolledBack] as $stale) {
                    expectFailure(ExpiredOutbox::class, static fn () => publishOrderPlaced($stale, $second));
                }
                publishOrderPlaced($outbox, $second);
            });
            expectOrdersAndEvents($observer, $first, $second);
        },
    'a library opening its own connection hits the checkout writer lock' =>
        static function (CheckoutDatabase $db, PDO $observer, string $mode) use ($first): void {
            $db->checkout($mode, static function ($outbox) use ($db, $observer, $first): void {
                $db->placeOrder($first);
                $error = expectFailure(PDOException::class, static function () use ($observer, $first): void {
                    $observer->prepare(
                        "INSERT INTO outbox (event_id, order_id, event_type, payload) VALUES (?, ?, 'order.placed', '{}')",
                    )->execute([$first->eventId, $first->orderId]);
                });
                expectSame(5, $error->errorInfo[1]); // SQLITE_BUSY
                publishOrderPlaced($outbox, $first);
            });
            expectOrdersAndEvents($observer, $first);
        },
];

$failures = 0;
foreach (['PDO', 'DBAL'] as $backend) {
    foreach (['callback', 'interface'] as $mode) {
        foreach ($scenarios as $name => $scenario) {
            try {
                withCheckoutDatabase(
                    $backend,
                    static fn (CheckoutDatabase $db, PDO $observer) => $scenario($db, $observer, $mode, $backend),
                );
                printf("PASS  %s / %s  %s\n", $backend, $mode, $name);
            } catch (Throwable $error) {
                fprintf(STDERR, "FAIL  %s / %s  %s\n%s\n", $backend, $mode, $name, $error);
                $failures++;
            }
        }
    }
}

try {
    withCheckoutDatabase('DBAL', static function (CheckoutDatabase $db, PDO $observer, Connection $connection) use ($first): void {
        $connection->beginTransaction();
        $db->placeOrder($first);
        $connection->beginTransaction();
        $native = $connection->getNativeConnection();
        $native->prepare(
            "INSERT INTO outbox (event_id, order_id, event_type, payload) VALUES (?, ?, 'order.placed', ?)",
        )->execute([
            $first->eventId,
            $first->orderId,
            json_encode(['order_id' => $first->orderId, 'total_cents' => $first->totalCents], JSON_THROW_ON_ERROR),
        ]);
        $native->commit();
        expectSame(false, $native->inTransaction());
        expectSame(2, $connection->getTransactionNestingLevel());
        $error = expectFailure(DriverException::class, $connection->rollBack(...));
        expectSame(true, str_contains($error->getMessage(), 'no such savepoint'));
        expectOrdersAndEvents($observer, $first);
    });
    echo "PASS  DBAL / native PDO  premature commit defeats savepoint rollback\n";
} catch (Throwable $error) {
    fprintf(STDERR, "FAIL  DBAL / native PDO  premature commit defeats savepoint rollback\n%s\n", $error);
    $failures++;
}

foreach (['PDO', 'DBAL'] as $backend) {
    try {
        withCheckoutDatabase($backend, static function (CheckoutDatabase $db, PDO $observer, PDO|Connection $connection) use ($first): void {
            $isDbal = $connection instanceof Connection;
            $appendReturned = false;
            $error = expectFailure(
                $isDbal ? ForeignKeyConstraintViolationException::class : PDOException::class,
                static function () use ($db, $first, &$appendReturned): void {
                    $db->checkout('callback', static function ($outbox) use ($db, $first, &$appendReturned): void {
                        $db->execute('PRAGMA defer_foreign_keys = ON');
                        // The expected order never arrived. SQLite checks the reference at commit.
                        publishOrderPlaced($outbox, $first);
                        $appendReturned = true;
                    });
                },
            );
            expectSame(true, $appendReturned);
            expectSame(true, str_contains($error->getMessage(), 'FOREIGN KEY constraint failed'));
            expectOrdersAndEvents($observer);

            // Record DBAL 4.4.5 behavior. Its transaction level and SQLite's disagree.
            $native = $isDbal ? $connection->getNativeConnection() : $connection;
            expectSame($isDbal, $native->inTransaction());
            expectSame((int) $isDbal, (int) $native->query('SELECT COUNT(*) FROM outbox')->fetchColumn());
            if ($isDbal) {
                expectSame(0, $connection->getTransactionNestingLevel());
                expectFailure(NoActiveTransaction::class, $connection->rollBack(...));
            }
        });
        printf("PASS  %s / callback  deferred constraint fails at commit, connection state checked\n", $backend);
    } catch (Throwable $error) {
        fprintf(STDERR, "FAIL  %s / callback  deferred constraint fails at commit\n%s\n", $backend, $error);
        $failures++;
    }
}

exit($failures === 0 ? 0 : 1);
