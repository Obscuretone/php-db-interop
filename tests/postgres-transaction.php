<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Illuminate\Container\Container;
use Symfony\Bridge\Doctrine\Messenger\DoctrineDbalTransactionMiddleware;
use Symfony\Component\Messenger\Bridge\Doctrine\Inbox\DoctrineInbox;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransportFactory;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\InboxMiddleware;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/DoctrineFixtureRegistry.php';
require __DIR__ . '/Store.php';

$socket = $argv[1] ?? '';
Lab\checkSocket($socket);

function expect(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('Expected %s, received %s.', json_encode($expected), json_encode($actual)));
    }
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

function openDatabase(string $backend, string $socket): Connection
{
    $connection = DriverManager::getConnection($backend === 'PostgreSQL'
        ? ['driver' => 'pdo_pgsql', 'host' => $socket, 'port' => 55432, 'user' => 'phpdb_fixture', 'dbname' => 'postgres']
        : ['driver' => 'pdo_sqlite', 'memory' => true]);
    if ($backend === 'SQLite') {
        $connection->executeStatement('PRAGMA foreign_keys = ON');
    }
    return $connection;
}

/** @return list<int> */
function orderIds(Connection $db): array
{
    return array_map(intval(...), $db->fetchFirstColumn('SELECT id FROM orders ORDER BY id'));
}

final class ReserveOrder
{
}

function exerciseHandler(Connection $db, string $backend, bool $useSavepoint): void
{
    $db->executeStatement('CREATE TEMP TABLE orders (id INTEGER PRIMARY KEY)');
    $db->executeStatement('INSERT INTO orders VALUES (1)');
    $suffix = $useSavepoint ? 'with_savepoint' : 'without_savepoint';
    $inboxTable = 'phpdb_ack_inbox_' . $suffix;
    $transportTable = 'phpdb_ack_transport_' . $suffix;
    $inbox = new DoctrineInbox($db, tableName: $inboxTable, gcProbability: 0.0);
    $inbox->setup();
    $registry = new FixtureRegistry(['inventory' => $db]);
    $transport = (new DoctrineTransportFactory($registry))->createTransport(
        'doctrine://inventory',
        ['auto_setup' => false, 'table_name' => $transportTable],
        new PhpSerializer(),
    );
    $transport->setup();
    $locator = new Container();
    $locator->instance('orders', $inbox);
    $bus = new MessageBus([
        new DoctrineDbalTransactionMiddleware($registry),
        new InboxMiddleware($locator),
        new HandleMessageMiddleware(new HandlersLocator([
            ReserveOrder::class => [static function (ReserveOrder $message) use ($db, $useSavepoint): void {
                $db->executeStatement('INSERT INTO orders VALUES (2)');
                // Model an application that catches a duplicate as a successful no-op.
                $duplicate = static fn () => $db->executeStatement('INSERT INTO orders VALUES (1)');
                failsWith(
                    UniqueConstraintViolationException::class,
                    $useSavepoint ? static fn () => $db->transactional($duplicate) : $duplicate,
                );
            }],
        ])),
    ]);

    $transport->send(new Envelope(new ReserveOrder(), [new MessageIdStamp('source:reserve:2')]));
    $deliveries = iterator_to_array($transport->get(), preserve_keys: false);
    expect(1, count($deliveries));
    $bus->dispatch($deliveries[0]->with(new ReceivedStamp('orders')));
    // Demonstrate the normal acknowledgment branch after a successful dispatch.
    $transport->ack($deliveries[0]);
    expect(0, (int) $db->fetchOne('SELECT COUNT(*) FROM ' . $transportTable));
    $survived = $backend === 'SQLite' || $useSavepoint;
    expect($survived ? [1, 2] : [1], orderIds($db));
    expect((int) $survived, (int) $db->fetchOne('SELECT COUNT(*) FROM ' . $inboxTable));
}

$comparisons = [
    'deferred foreign key at commit' => static function (Connection $db, string $backend): void {
        $db->executeStatement('CREATE TEMP TABLE orders (id INTEGER PRIMARY KEY)');
        $db->executeStatement('CREATE TEMP TABLE outbox (
            order_id INTEGER REFERENCES orders(id) DEFERRABLE INITIALLY DEFERRED
        )');
        $pdo = $db->getNativeConnection();
        $error = failsWith(ForeignKeyConstraintViolationException::class, static function () use ($db): void {
            $db->transactional(static function (Connection $transaction): void {
                $transaction->executeStatement('INSERT INTO orders VALUES (1)');
                $transaction->executeStatement('INSERT INTO outbox VALUES (99)');
            });
        });
        $sqlite = $backend === 'SQLite';
        expect($sqlite ? '23000' : '23503', $error->getSQLState());
        expect(0, $db->getTransactionNestingLevel());
        expect($sqlite, $pdo->inTransaction());
        expect($sqlite ? [1] : [], orderIds($db));
        if ($sqlite) {
            // Recovery for this isolated probe. The framework no longer tracks the open transaction.
            $pdo->rollBack();
        }
        $db->transactional(static fn (Connection $transaction) => $transaction->executeStatement('INSERT INTO orders VALUES (2)'));
        expect([2], orderIds($db));
    },
    'caught duplicate without a savepoint, then PDO commit' => static function (Connection $db, string $backend): void {
        $db->executeStatement('CREATE TEMP TABLE orders (id INTEGER PRIMARY KEY)');
        $db->executeStatement('INSERT INTO orders VALUES (1)');
        $pdo = $db->getNativeConnection();
        $pdo->beginTransaction();
        $pdo->exec('INSERT INTO orders VALUES (2)');
        $duplicate = failsWith(PDOException::class, static fn () => $pdo->exec('INSERT INTO orders VALUES (1)'));
        expect($backend === 'SQLite' ? '23000' : '23505', $duplicate->errorInfo[0]);
        expect(true, $pdo->inTransaction());
        if ($backend === 'SQLite') {
            $pdo->exec('INSERT INTO orders VALUES (3)');
        } else {
            $aborted = failsWith(PDOException::class, static fn () => $pdo->exec('INSERT INTO orders VALUES (3)'));
            expect('25P02', $aborted->errorInfo[0]);
        }
        expect(true, $pdo->commit());
        expect(false, $pdo->inTransaction());
        expect($backend === 'SQLite' ? [1, 2, 3] : [1], orderIds($db));
    },
    'duplicate inbox insert rolls back only its savepoint' => static function (Connection $db): void {
        $db->executeStatement('CREATE TEMP TABLE orders (id INTEGER PRIMARY KEY)');
        // The real inbox implementation supplies its own insert and savepoint.
        $db->executeStatement('CREATE TEMP TABLE inbox_probe (
            consumer VARCHAR(190) NOT NULL,
            message_id VARCHAR(190) NOT NULL,
            handled_at TIMESTAMP NOT NULL,
            PRIMARY KEY (consumer, message_id)
        )');
        $inbox = new DoctrineInbox($db, tableName: 'inbox_probe', gcProbability: 0.0);
        $db->transactional(static function (Connection $transaction) use ($inbox): void {
            expect(true, $inbox->record('orders', 'producer:41'));
            $transaction->executeStatement('INSERT INTO orders VALUES (1)');
        });
        $db->transactional(static function (Connection $transaction) use ($inbox): void {
            $transaction->executeStatement('INSERT INTO orders VALUES (2)');
            expect(false, $inbox->record('orders', 'producer:41'));
            expect(1, $transaction->getTransactionNestingLevel());
            expect(true, $inbox->record('orders', 'producer:42'));
            $transaction->executeStatement('INSERT INTO orders VALUES (3)');
        });
        expect([1, 2, 3], orderIds($db));
        expect(2, (int) $db->fetchOne('SELECT COUNT(*) FROM inbox_probe'));
    },
    'dispatch and acknowledgment after a caught handler duplicate' =>
        static fn (Connection $db, string $backend) => exerciseHandler($db, $backend, useSavepoint: false),
    'savepoint preserves order and inbox receipt after a caught handler duplicate' =>
        static fn (Connection $db, string $backend) => exerciseHandler($db, $backend, useSavepoint: true),
];

foreach (['SQLite', 'PostgreSQL'] as $backend) {
    foreach ($comparisons as $name => $comparison) {
        $db = openDatabase($backend, $socket);
        try {
            $comparison($db, $backend);
            printf("PASS  %-10s  %s\n", $backend, $name);
        } finally {
            $db->close();
        }
    }
}

$dsn = "pgsql:host=$socket;port=55432;dbname=postgres";
$listener = PDO::connect($dsn, 'phpdb_fixture');
$sender = PDO::connect($dsn, 'phpdb_fixture');
expect(true, $listener instanceof Pdo\Pgsql);
$listener->exec('LISTEN phpdb_probe');

$sender->beginTransaction();
$sender->exec("NOTIFY phpdb_probe, 'discarded'");
$sender->rollBack();
$listener->query('SELECT 1')->closeCursor();
expect(false, $listener->getNotify(PDO::FETCH_ASSOC, 0));

$sender->beginTransaction();
$sender->exec("NOTIFY phpdb_probe, 'order:42'");
$sender->exec("NOTIFY phpdb_probe, 'order:42'");
$listener->query('SELECT 1')->closeCursor();
expect(false, $listener->getNotify(PDO::FETCH_ASSOC, 0));
$sender->commit();
$notification = $listener->getNotify(PDO::FETCH_ASSOC, 1000);
expect('order:42', $notification['payload'] ?? null);
expect(false, $listener->getNotify(PDO::FETCH_ASSOC, 0));

$lateListener = PDO::connect($dsn, 'phpdb_fixture');
$lateListener->exec('LISTEN phpdb_probe');
$lateListener->query('SELECT 1')->closeCursor();
expect(false, $lateListener->getNotify(PDO::FETCH_ASSOC, 0));
printf("PASS  PostgreSQL  NOTIFY waits for commit, suppresses rollback, and does not replay to a late listener\n");
printf("Versions: PostgreSQL %s, SQLite %s, PHP %s\n",
    $sender->getAttribute(PDO::ATTR_SERVER_VERSION),
    (new PDO('sqlite::memory:'))->getAttribute(PDO::ATTR_SERVER_VERSION),
    PHP_VERSION,
);
