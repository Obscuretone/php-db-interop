# Integrating a PHP library

[Overview](../README.md) · [Specification](../proposed/database.md) · [Rationale](../proposed/database-meta.md) · **Integration guide** · [Test results](database-tests.md)

The [inventory example](../example/inventory.php) imports three products,
tries to reserve the same item twice and reports low stock. Run it against
the same in-memory SQLite schema through two different PHP APIs.
Use PHP 8.4 with PDO SQLite from the repository root.

```sh
php example/inventory.php
composer install
php example/inventory.php dbal
```

Both runs produce the [same output](../README.md#quick-start). Only the
second needs Composer. Each starts with a fresh database.

## 1. Supply the connection

The application chooses how to open the database. The default is `pdo`.
Passing `dbal` selects Doctrine's own statement and result APIs.

```php
$provider = match ($driver) {
    'pdo' => new Provider(static fn () => new PDO('sqlite::memory:')),
    'dbal' => new Provider(static fn () => DriverManager::getConnection([
        'driver' => 'pdo_sqlite',
        'memory' => true,
    ])),
    default => throw new InvalidArgumentException('Use pdo or dbal.'),
};
```

The [provider](../example/Database/Provider.php) calls the selected factory
once per lease. If the application already manages a connection, the
factory can return that object. In a worker, resolve the current tenant
inside the factory so the next job gets the right database.

## 2. Lend it to the library

The example creates the table inside the callback to keep the demo
self-contained. An application would normally create it in a migration.

```php
$provider->withConnection(static function (ConnectionInterface $db): void {
    $db->execute('CREATE TABLE inventory (
        sku VARCHAR(64) NOT NULL PRIMARY KEY,
        stock INTEGER NOT NULL CHECK (stock >= 0)
    )');
    $inventory = new Inventory($db);
    $inventory->import([['cable', 5], ['hub', 12], ['mouse', 2]]);

    echo $inventory->reserve('cable', 3) ? "Reserved 3 cables\n" : "Unavailable\n";
    echo $inventory->reserve('cable', 3) ? "Reserved 3 cables\n" : "Insufficient stock\n";

    foreach (lowStock($db, 4) as $item) {
        printf("%s  %d\n", $item['sku'], $item['stock']);
    }
});
```

The [inventory class](../example/Database/Inventory.php) and
[report](../example/stock-report.php) only receive `ConnectionInterface`.
A connection, prepared statement or open result expires when the callback
ends. Finish reading there. Returning a generator leaves it holding an
expired connection.

## 3. Import and reserve stock

The importer prepares once and supplies a complete list of values for
each product.

```php
public function import(iterable $products): void
{
    $insert = $this->db->prepare('INSERT INTO inventory (sku, stock) VALUES (?, ?)');
    try {
        foreach ($products as [$sku, $stock]) {
            $insert->execute([$sku, $stock]);
        }
    } finally {
        $insert->close();
    }
}
```

Each insert is a separate execution. If the entire import must succeed or
fail together, let the host run it in a transaction. An application that
already owns the transaction can lend its writer directly. Another can
supply the [optional manager](../proposed/database.md#74-atomic-units-of-work).

The reservation checks stock and subtracts the requested quantity in
one update. Both occurrences of `:units` receive the same value.

```php
public function reserve(string $sku, int $units): bool
{
    if ($units <= 0) {
        throw new InvalidArgumentException('Reserve a positive quantity.');
    }
    $changed = $this->db->execute(
        'UPDATE inventory SET stock = stock - :units WHERE sku = :sku AND stock >= :units',
        ['sku' => $sku, 'units' => $units]
    );
    return match ($changed) {
        0 => false,
        1 => true,
        default => throw new RuntimeException('Check the reservation before attempting another write.'),
    };
}
```

The SKU is unique and a successful reservation always changes the row.
One affected row confirms the change. Zero means a missing SKU or too
little stock. An unknown count leaves the caller without confirmation.
Reconcile the reservation before attempting another write. For a request
that may be repeated, the [receipt example](research/page-edit.md#making-the-edit-safe-to-retry)
shows how to bind a stable request ID to a stored change.

## 4. Read the report

The first order reduces the cable stock from five to two. The next order
needs three, so it cannot change the row. `lowStock($db, 4)` returns the
cable and mouse rows in SKU order. The [report](../example/stock-report.php)
materializes both rows.

For an export, process each row as it arrives. This version writes CSV to
standard output inside the same callback. The `finally` block releases the
cursor if the writer stops early.

```php
$rows = $db->query('SELECT sku, stock FROM inventory ORDER BY sku');
try {
    foreach ($rows as $row) {
        if (fputcsv(STDOUT, [$row['sku'], $row['stock']], escape: '') === false) {
            throw new RuntimeException('Export failed.');
        }
    }
} finally {
    $rows->close();
}
```

The driver may still buffer rows. A join with two columns named `id` needs
unique aliases for associative access. Otherwise inspect `columns()` and
read both values in order with `fetchNumeric()`.

## Adapting the example

The following examples are independent. Each uses the `$db` supplied to
the callback. The framework example runs in application setup.

### Filters and sort columns

Bind one value per marker. Here an empty selection means no rows. Only
the two supported column names can enter the SQL through the sort option.

```php
$skus = ['mouse', 'cable'];
$sort = 'sku';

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

Quote a schema and table [separately](../proposed/database.md#23-dialects-and-identifiers).
A bound parameter represents a value. It cannot choose a table or authorize
a sort column.

### Generated keys

Suppose `receipts.id` is generated by the database. This example assumes
a single successful insert on one of the three tested engines.

```php
$sql = 'INSERT INTO receipts (sku) VALUES (?)';
if ($db->dialect() === 'mysql') {
    $db->execute($sql, ['cable']);
    $keys = $db->query('SELECT LAST_INSERT_ID() AS id');
} else {
    $keys = $db->query($sql . ' RETURNING id', ['cable']);
}
try {
    $id = $keys->fetch()['id'] ?? throw new RuntimeException('Missing receipt ID.');
} finally {
    $keys->close();
}
```

[PostgreSQL](https://www.postgresql.org/docs/17/dml-returning.html) and
[SQLite](https://www.sqlite.org/lang_returning.html) can return the ID as a
row. On [MySQL](https://dev.mysql.com/doc/refman/8.4/en/information-functions.html#function_last-insert-id),
read the identity immediately on the same writer. An ignored insert or
a multi-row insert needs its own policy.

### Framework routing

A direct write through a framework's PDO handle can bypass query events,
logging and routing. In the [Illuminate example](../tests/database-hosts.php),
`$host` is a connection with sticky reads enabled. The application marks
every writer lease as modified on release.

```php
$writer = new Provider(
    $host->getPdo(...),
    static function () use ($host): void {
        $host->recordsHaveBeenModified();
    }
);
```

This can send extra reads to the primary. It does not restore missed
events. The [routing comparison](../proposed/database-meta.md#why-connection-ownership-matters)
shows the observed effect. A real pool must also reset or discard the
session before lending it again.

### Values, schema and failures

| Task | Practice |
| --- | --- |
| Preserve exact amounts | Use integer minor units or decimal text with an exact database type. A floating-point column can round the value. |
| Store bytes | Pass `new \Obscuretone\Database\Binary("\0\xffA")` to a `BYTEA` column on PostgreSQL or a `BLOB` on SQLite or MySQL. The [result adapter](../example/Database/Result.php) returns bytes as a PHP string. |
| Check a migration | Inject a [schema inspector](../example/Database/Catalog.php). Read `columns('inventory')` in declaration order. Use `primaryKeyPosition` for key order. [MySQL DDL](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html) can commit implicitly. |
| Diagnose a failed statement | Pass the caught exception to [`sqlState($failure)`](../example/Database/Diagnostics.php) if available. Preserve the exception and keep SQL and values out of logs. A failed write can still have taken effect. |

See the [shared scenarios](database-tests.md#shared-scenarios) for the
driver-specific assertions behind these examples.
