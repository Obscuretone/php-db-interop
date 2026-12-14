# Using the database interfaces

[README](../README.md) · [Specification](../proposed/database.md) · [Test setup](database-tests.md)

## Start with a host

Run `composer install` from the repository root for the framework adapters.
The following script works from a checkout with PHP 8.4 and PDO SQLite.
Only the host knows how to open a connection.

```php
<?php

use DatabaseExample\Inventory;
use DatabaseExample\Provider;
use Obscuretone\Database\ConnectionInterface;

use function DatabaseExample\lowStock;

require 'example/database-autoload.php';
require 'example/stock-report.php';

$provider = new Provider(static fn () => new PDO('sqlite::memory:'));
$items = $provider->withConnection(static function (ConnectionInterface $db): array {
    $db->execute('CREATE TABLE inventory (sku VARCHAR(64) PRIMARY KEY, stock INTEGER NOT NULL)');
    $inventory = new Inventory($db);
    $inventory->import([['cable', 5], ['hub', 12]]);
    $inventory->reserve('cable', 3);
    return lowStock($db, 4);
});

echo json_encode($items, JSON_THROW_ON_ERROR), PHP_EOL;
```

The returned array contains one cable entry with stock 2. The result has
been consumed before the provider releases the connection. Returning a lazy
generator here would leave it holding an expired connection.

### Existing connections

Choose the binding in application setup. In these examples the variables
are already configured application connections. Give the library only the
`ConnectionInterface` it receives inside `withConnection()`.

```php
$pdoHost = new Provider(static fn () => $pdo);
$doctrineHost = new Provider(static fn () => $dbal);
$postgresHost = new Provider(static fn () => $pgConnection);
```

The [driver code](../example/Database/Drivers.php) uses PDO prepared
statements, DBAL's own statement API or PostgreSQL's parameter protocol.
The host retains responsibility for the raw handle. In a worker, resolve
the tenant inside the provider's open callback on each lease. The
[provider](../example/Database/Provider.php) releases statements on exit and
can call a host-supplied release function with the handle and any failure.
A real pool must reset or discard the session according to its own policy.

### Framework routing

A write through a framework's PDO handle can bypass the framework's query
events and read/write bookkeeping. Prefer the host's own database API where
those features matter. The [Illuminate control](../tests/database-hosts.php)
uses a conservative binding for operations expected to write.

```php
$writer = new Provider(
    $host->getPdo(...),
    static function () use ($host): void {
        $host->recordsHaveBeenModified();
    }
);
```

Here `$host` is an Illuminate connection with sticky reads enabled. Marking
every writer lease can cause extra reads on the primary. This example
addresses routing only. It cannot reconstruct missed middleware calls,
query logging or framework events. Bind read-only reporting separately
when replica lag is acceptable.

## Prepare once and bind each row

```php
$insert = $db->prepare('INSERT INTO inventory (sku, stock) VALUES (:sku, :stock)');
try {
    foreach ($incoming as $row) {
        $insert->execute(['sku' => $row['sku'], 'stock' => $row['stock']]);
    }
} finally {
    $insert->close();
}
```

Each execution needs a complete set of values. A missing field is an error.
Pass `null` explicitly for SQL NULL. Without a surrounding transaction,
earlier inserts can survive a later failure. Use the host's native manager
or an optional [transaction manager](../src/Database/TransactionManagerInterface.php)
when the whole import needs to succeed together.

### Reserve without a read followed by a blind write

The [inventory service](../example/Database/Inventory.php) checks the quantity
and applies the change in the same update. It rejects zero or negative
requests before touching the database.

```php
$changed = $db->execute(
    'UPDATE inventory SET stock = stock - :units WHERE sku = :sku AND stock >= :units',
    ['sku' => 'cable', 'units' => 3]
);
```

For this schema and these drivers, one means the reservation succeeded.
Zero means the SKU was missing or stock was insufficient. An unavailable
count is `null`. If a reservation must survive retries or a lost reply,
give the operation a stable business ID. The [page edit example](page-edit.md)
shows a receipt and pending jobs saved alongside the change.

## Read rows

- `fetch()` returns the next row keyed by its labels. A query with no rows
  returns `null` from the first fetch. A row with a nullable field remains
  an array even if every field is null.
- `fetchNumeric()` preserves column order and duplicate labels. Inspect
  `columns()` for the original names. Use aliases for associative joins.
- `foreach` consumes the same cursor. Use `finally` when returning early
  or calling application code that might throw. The [stock report](../example/stock-report.php)
  deliberately materializes its small result. For large exports process
  one row at a time and check the driver's buffering policy.

```php
$result = $db->query('SELECT sku, stock FROM inventory ORDER BY sku');
try {
    foreach ($result as $row) {
        $writeCsv([$row['sku'], $row['stock']]);
    }
} finally {
    $result->close();
}
```

### Dynamic filters and identifiers

A parameter stands for one value. Build one marker per list element and
decide what an empty list means before making the call. For a dynamic sort
column, choose a name from an allowlist and quote only that component.

```php
if (!in_array($sort, ['sku', 'stock'], true)) {
    throw new InvalidArgumentException('Unknown sort column.');
}
$items = [];
if ($skus !== []) {
    $markers = implode(', ', array_fill(0, count($skus), '?'));
    $order = $db->quoteIdentifier($sort);
    $items = iterator_to_array($db->query(
        "SELECT sku, stock FROM inventory WHERE sku IN ($markers) ORDER BY $order",
        array_values($skus)
    ), false);
}
```

For a qualified name quote the schema and table independently. Do not
accept arbitrary SQL from a request. Someone who can issue arbitrary SQL
can exercise whatever privileges the underlying session has.

### Exact values and binary data

```php
$db->execute(
    'INSERT INTO attachments (id, payload, note) VALUES (?, ?, ?)',
    [42, new \Obscuretone\Database\Binary("\0\xffA"), null]
);
```

Choose a binary column, such as `BYTEA` on PostgreSQL or `BLOB` on SQLite
and MySQL. The trial materializes binary values as PHP strings. For money
use a suitable exact database type or integer minor units. Binding decimal
text to a floating-point column cannot preserve arbitrary precision. The
tests store exact text to isolate the binding behavior.

## Generated keys

For a single insert, the following alternatives run inside the same lease.
The application knows that `receipts.id` is an automatically generated key.

```php
if ($db->dialect() === 'mysql') {
    $db->execute('INSERT INTO receipts (sku) VALUES (?)', [$sku]);
    $keys = $db->query('SELECT LAST_INSERT_ID() AS id');
} else {
    $keys = $db->query('INSERT INTO receipts (sku) VALUES (?) RETURNING id', [$sku]);
}
try {
    $id = $keys->fetch()['id'] ?? throw new RuntimeException('Missing receipt ID.');
} finally {
    $keys->close();
}
```

The second branch assumes the tested [PostgreSQL](https://www.postgresql.org/docs/17/dml-returning.html)
or [SQLite](https://www.sqlite.org/lang_returning.html) version supports
`RETURNING`. [MySQL keeps the generated identity per connection](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html#function_last-insert-id).
Read it immediately on the same writer after a successful insert.
Multi-row insert IDs, ignored inserts and generated values changed by
triggers require separate engine-specific decisions.

## Inspect schema and handle errors

An application can inject [schema inspection](../src/Database/SchemaInspectorInterface.php)
into a migration checker. The trial [catalog](../example/Database/Catalog.php)
lists base tables and columns in the current schema. The list of columns
follows declaration order. A composite primary key has its own ordinal order.

```php
$schema = new \DatabaseExample\Catalog($db);
foreach ($schema->columns('inventory') as $column) {
    printf("%s %s\n", $column->name, $column->nativeType);
}
```

Keep migration DDL on a connection selected for that purpose. For example,
[MySQL can implicitly commit around DDL](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html).
A general SQL interface cannot promise portable rollback of schema changes.

Handle driver errors at the application boundary. The optional
[diagnostic service](../example/Database/Diagnostics.php) can inspect an
exception's SQLSTATE. It cannot tell whether a lost write took effect.
Capture useful context without copying sensitive SQL or bound values into logs.

```php
try {
    $db->execute('INSERT INTO inventory (sku, stock) VALUES (?, ?)', ['cable', 5]);
} catch (Throwable $failure) {
    $state = (new \DatabaseExample\Diagnostics())->sqlState($failure);
    $recordFailure('inventory.import', $state);
    throw $failure;
}
```
