<?php

declare(strict_types=1);

// A fault-injection child exits without sending a response to its parent.
const INTERRUPTED = 75;
const REQUEST_CONFLICT = 65;
const CUSTOMER = 'CUSTOMER-204';
const REQUEST_KEY = 'checkout-20261213-663a';
const SKU = 'GEAR-073';
const SOURCE = 'urn:phpdb:checkout:east';

function openStore(string $file): PDO
{
    $db = new PDO('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys = ON');
    return $db;
}

function execute(PDO $db, string $sql, array $parameters): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function checkout(PDO $db, string $stop, int $units, string $source): int
{
    $db->beginTransaction();
    $insert = execute($db, '
        INSERT INTO orders (customer, request_key, sku, units) VALUES (?, ?, ?, ?)
        ON CONFLICT (customer, request_key) DO NOTHING
    ', [CUSTOMER, REQUEST_KEY, SKU, $units]);
    $order = execute($db, '
        SELECT id, sku, units FROM orders WHERE customer = ? AND request_key = ?
    ', [CUSTOMER, REQUEST_KEY])->fetch(PDO::FETCH_ASSOC);
    if ($order === false) {
        throw new RuntimeException('The checkout row is missing.');
    }
    if ($order['sku'] !== SKU || (int) $order['units'] !== $units) {
        $db->rollBack();
        exit(REQUEST_CONFLICT);
    }
    $orderId = (int) $order['id'];
    if ($insert->rowCount() === 1) {
        execute($db, '
            INSERT INTO outbox (source, event_id, order_id, payload) VALUES (?, ?, ?, ?)
        ', [
            $source,
            'order-placed:' . $orderId,
            $orderId,
            json_encode(['order_id' => $orderId, 'sku' => SKU, 'units' => $units], JSON_THROW_ON_ERROR),
        ]);
    }
    if ($stop === 'before-commit') {
        exit(INTERRUPTED);
    }
    $db->commit();
    if ($stop === 'after-commit') {
        exit(INTERRUPTED);
    }
    return $orderId;
}

function relay(PDO $outbox, PDO $inventory, string $receipt, string $stop, ?string $deliveryId): void
{
    $event = $outbox->query('SELECT source, event_id, payload FROM outbox WHERE acknowledged = 0 ORDER BY order_id LIMIT 1')
        ->fetch(PDO::FETCH_ASSOC);
    if ($event === false) {
        return;
    }
    $payload = json_decode($event['payload'], true, flags: JSON_THROW_ON_ERROR);

    $inventory->beginTransaction();
    $firstDelivery = true;
    if ($receipt !== 'none') {
        $id = $receipt === 'per-delivery'
            ? ($deliveryId ?? throw new LogicException('A delivery ID is required for this control.'))
            : $event['event_id'];
        $insert = execute($inventory, '
            INSERT INTO receipts (source, event_id) VALUES (?, ?)
            ON CONFLICT (source, event_id) DO NOTHING
        ', [$event['source'], $id]);
        $firstDelivery = $insert->rowCount() === 1;
    }
    if ($receipt === 'separate') {
        // Negative control: commit the receipt before doing the work it claims.
        $inventory->commit();
        if ($stop === 'after-receipt-commit') {
            exit(INTERRUPTED);
        }
        $inventory->beginTransaction();
    }
    if ($firstDelivery) {
        $change = execute($inventory, '
            UPDATE inventory SET reserved = reserved + ? WHERE sku = ?
        ', [$payload['units'], $payload['sku']]);
        if ($change->rowCount() !== 1) {
            throw new RuntimeException('The inventory row is missing.');
        }
    }
    if ($stop === 'before-inventory-commit') {
        exit(INTERRUPTED);
    }
    $inventory->commit();
    if ($stop === 'before-ack') {
        exit(INTERRUPTED);
    }
    execute($outbox, 'UPDATE outbox SET acknowledged = 1 WHERE event_id = ?', [$event['event_id']]);
}

if (($argv[1] ?? null) === 'checkout') {
    echo checkout(openStore($argv[2]), $argv[3], (int) $argv[4], $argv[5] ?? SOURCE), PHP_EOL;
    exit;
}
if (($argv[1] ?? null) === 'relay') {
    relay(openStore($argv[2]), openStore($argv[3]), $argv[4], $argv[5], $argv[6] ?? null);
    exit;
}

/** @return array{int, string} */
function runChild(string ...$arguments): array
{
    $child = proc_open(
        [PHP_BINARY, __FILE__, ...$arguments],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
    );
    if (!is_resource($child)) {
        throw new RuntimeException('Could not start the fixture child.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($child), trim($output ?: '')];
}

function expectSame(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('Expected %s, got %s', json_encode($expected), json_encode($actual)));
    }
}

/** @return array{int, int, int, int, int} order count, event count, pending count, reserved units, receipt count */
function snapshot(PDO $orders, PDO $inventory): array
{
    return [
        (int) $orders->query('SELECT COUNT(*) FROM orders')->fetchColumn(),
        (int) $orders->query('SELECT COUNT(*) FROM outbox')->fetchColumn(),
        (int) $orders->query('SELECT COUNT(*) FROM outbox WHERE acknowledged = 0')->fetchColumn(),
        (int) $inventory->query('SELECT reserved FROM inventory')->fetchColumn(),
        (int) $inventory->query('SELECT COUNT(*) FROM receipts')->fetchColumn(),
    ];
}

function withStores(Closure $scenario): void
{
    $files = [];
    try {
        for ($i = 0; $i < 2; $i++) {
            $file = tempnam(sys_get_temp_dir(), 'phpdb-delivery-');
            if ($file === false) {
                throw new RuntimeException('Could not create the delivery fixture database.');
            }
            $files[] = $file;
        }
        [$orderPath, $inventoryPath] = $files;
        $orders = openStore($orderPath);
        $inventory = openStore($inventoryPath);
        $orders->exec('
            CREATE TABLE orders (
                id INTEGER PRIMARY KEY,
                customer TEXT NOT NULL,
                request_key TEXT NOT NULL,
                sku TEXT NOT NULL,
                units INTEGER NOT NULL CHECK (units > 0),
                UNIQUE (customer, request_key)
            );
            CREATE TABLE outbox (
                source TEXT NOT NULL,
                event_id TEXT PRIMARY KEY NOT NULL,
                order_id INTEGER NOT NULL UNIQUE REFERENCES orders(id),
                payload TEXT NOT NULL,
                acknowledged INTEGER NOT NULL DEFAULT 0
            );
        ');
        $inventory->exec('
            CREATE TABLE inventory (sku TEXT PRIMARY KEY NOT NULL, reserved INTEGER NOT NULL);
            CREATE TABLE receipts (
                source TEXT NOT NULL,
                event_id TEXT NOT NULL,
                PRIMARY KEY (source, event_id)
            );
        ');
        execute($inventory, 'INSERT INTO inventory (sku, reserved) VALUES (?, 0)', [SKU]);
        $scenario($orders, $inventory, $orderPath, $inventoryPath);
    } finally {
        unset($orders, $inventory);
        foreach ($files as $file) {
            unlink($file);
        }
    }
}

foreach (['before-commit' => [0, 0, 0, 0, 0], 'after-commit' => [1, 1, 1, 0, 0]] as $stop => $expected) {
    withStores(static function ($orders, $inventory, $orderPath) use ($stop, $expected): void {
        expectSame([INTERRUPTED, ''], runChild('checkout', $orderPath, $stop, '3'));
        expectSame($expected, snapshot($orders, $inventory));
        expectSame([0, '1'], runChild('checkout', $orderPath, 'respond', '3'));
        expectSame([0, '1'], runChild('checkout', $orderPath, 'respond', '3'));
        expectSame('order-placed:1', $orders->query('SELECT event_id FROM outbox')->fetchColumn());
        expectSame([REQUEST_CONFLICT, ''], runChild('checkout', $orderPath, 'respond', '4'));
        expectSame([1, 1, 1, 0, 0], snapshot($orders, $inventory));
        expectSame(3, (int) $orders->query('SELECT units FROM orders')->fetchColumn());
        $payload = json_decode($orders->query('SELECT payload FROM outbox')->fetchColumn(), true, flags: JSON_THROW_ON_ERROR);
        expectSame(['order_id' => 1, 'sku' => SKU, 'units' => 3], $payload);
    });
    printf("PASS  checkout exits %s without replying, retry returns one order and event\n", $stop);
}

$relayCases = [
    'no receipt doubles the reservation after lost acknowledgment' =>
        ['none', 'before-ack', [1, 1, 1, 3, 0], [1, 1, 0, 6, 0]],
    'atomic receipt survives lost acknowledgment and prevents a second reservation' =>
        ['atomic', 'before-ack', [1, 1, 1, 3, 1], [1, 1, 0, 3, 1]],
    'new transport IDs make the same event look new to a per-delivery receipt' =>
        ['per-delivery', 'before-ack', [1, 1, 1, 3, 1], [1, 1, 0, 6, 2]],
    'receipt and reservation roll back together before inventory COMMIT' =>
        ['atomic', 'before-inventory-commit', [1, 1, 1, 0, 0], [1, 1, 0, 3, 1]],
    'a receipt committed separately loses the reservation after restart' =>
        ['separate', 'after-receipt-commit', [1, 1, 1, 0, 1], [1, 1, 0, 0, 1]],
];
foreach ($relayCases as $name => [$receipt, $stop, $beforeRetry, $afterRetry]) {
    withStores(static function ($orders, $inventory, $orderPath, $inventoryPath) use ($receipt, $stop, $beforeRetry, $afterRetry): void {
        expectSame([0, '1'], runChild('checkout', $orderPath, 'respond', '3'));
        expectSame([INTERRUPTED, ''], runChild('relay', $orderPath, $inventoryPath, $receipt, $stop, 'delivery-1'));
        expectSame($beforeRetry, snapshot($orders, $inventory));
        expectSame([0, ''], runChild('relay', $orderPath, $inventoryPath, $receipt, 'respond', 'delivery-2'));
        expectSame($afterRetry, snapshot($orders, $inventory));
        expectSame([0, ''], runChild('relay', $orderPath, $inventoryPath, $receipt, 'respond', 'delivery-3'));
        expectSame($afterRetry, snapshot($orders, $inventory));
    });
    printf("PASS  %s\n", $name);
}

withStores(static function ($east, $inventory, $eastPath, $inventoryPath): void {
    expectSame([0, '1'], runChild('checkout', $eastPath, 'respond', '3'));
    expectSame([0, ''], runChild('relay', $eastPath, $inventoryPath, 'atomic', 'respond'));
    expectSame([1, 1, 0, 3, 1], snapshot($east, $inventory));

    withStores(static function ($west, $unusedInventory, $westPath) use ($inventory, $inventoryPath): void {
        expectSame([0, '1'], runChild('checkout', $westPath, 'respond', '2', 'urn:phpdb:checkout:west'));
        expectSame('order-placed:1', $west->query('SELECT event_id FROM outbox')->fetchColumn());
        expectSame([0, ''], runChild('relay', $westPath, $inventoryPath, 'atomic', 'respond'));
        expectSame([1, 1, 0, 5, 2], snapshot($west, $inventory));
    });
});
echo "PASS  two event sources reuse a local ID without merging two orders\n";
