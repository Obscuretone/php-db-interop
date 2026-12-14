<?php

declare(strict_types=1);

// Intentionally unsafe. This is the design under test.
interface SqlWriter
{
    public function execute(string $sql, array $parameters = []): void;
}

function recordEvent(SqlWriter $writer, int $orderId, bool $commitEarly): void
{
    $writer->execute('INSERT INTO outbox (order_id) VALUES (?)', [$orderId]);
    if ($commitEarly) {
        $writer->execute('COMMIT');
    }
}

function checkRollback(bool $commitEarly): void
{
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
    $db->exec('CREATE TABLE outbox (order_id INTEGER)');

    $writer = new class ($db) implements SqlWriter {
        public function __construct(private PDO $db)
        {
        }

        public function execute(string $sql, array $parameters = []): void
        {
            $this->db->prepare($sql)->execute($parameters);
        }
    };

    $db->beginTransaction();
    $db->exec('INSERT INTO orders (id) VALUES (42)');
    recordEvent($writer, 42, $commitEarly);

    $pair = $db->query('SELECT COUNT(*) FROM orders JOIN outbox ON orders.id = outbox.order_id');
    if ((int) $pair->fetchColumn() !== 1) {
        throw new RuntimeException('Expected an order and its event before rollback.');
    }
    $pair->closeCursor();

    // Simulate a host failure. The participant may have already ended the transaction.
    $rolledBack = $db->inTransaction() && $db->rollBack();
    $orders = (int) $db->query('SELECT COUNT(*) FROM orders')->fetchColumn();
    $events = (int) $db->query('SELECT COUNT(*) FROM outbox')->fetchColumn();
    $expected = $commitEarly ? [false, 1, 1] : [true, 0, 0];
    if ([$rolledBack, $orders, $events] !== $expected || $db->inTransaction()) {
        throw new RuntimeException("Unexpected rollback result. Orders $orders, events $events.");
    }

    printf(
        "PASS  %-18s  host rollback %-11s  orders %d  events %d\n",
        $commitEarly ? 'Insert and COMMIT' : 'Insert only',
        $rolledBack ? 'succeeded' : 'unavailable',
        $orders,
        $events
    );
}

checkRollback(false);
checkRollback(true);
