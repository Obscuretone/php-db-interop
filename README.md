# Database Access for PHP

This proposed PSR gives PHP libraries a common interface for running SQL
on a connection supplied by the application.

[Specification](proposed/database.md) · [Rationale](proposed/database-meta.md) · [Integration guide](docs/database-usage.md) · [Test results](docs/database-tests.md)

## One report across three APIs

A stock report can use the same SQL through PDO, Doctrine DBAL and native
PostgreSQL. Each has a different API for binding parameters and reading
rows. With `ConnectionInterface`, the application chooses the driver,
tenant and read or write session. The library owns the query.

```php
use Obscuretone\Database\ConnectionInterface;

function lowStock(ConnectionInterface $db, int $limit): array
{
    $rows = $db->query(
        'SELECT sku, stock FROM inventory WHERE stock < ? ORDER BY sku',
        [$limit]
    );

    return iterator_to_array($rows, false);
}
```

The [report](example/stock-report.php) runs unchanged through all three
adapters. The [inventory service](example/Database/Inventory.php) also
prepares an import and reserves stock with a conditional update.

## Quick start

Run the [inventory example](example/inventory.php) with PHP 8.4 and PDO
SQLite. It uses an in-memory database and runs without Composer.

```sh
git clone https://github.com/Obscuretone/php-db-interop.git
cd php-db-interop
php example/inventory.php
```

```text
Reserved 3 cables
Insufficient stock
cable  2
mouse  2
```

The warehouse starts with five cables. The first order takes three. The
second asks for three more, so the update changes no rows. The report
lists each product with fewer than four units left.

To [switch the example to Doctrine DBAL](docs/database-usage.md), run
`composer install` followed by `php example/inventory.php dbal`.

## Reviewing the proposal

**Independent pre-draft.** This proposal has not been submitted to PHP-FIG.

The core covers connections, parameter binding, prepared statements,
results and failures. Hosts can supply [optional services](proposed/database.md#7-optional-interfaces)
for connection lifetime, schema inspection, SQLSTATE and atomic work.
Each database still defines its SQL syntax and affected-row counts.

The [test results](docs/database-tests.md#driver-results) cover eight
configurations of one prototype on SQLite, PostgreSQL and MySQL. The
[open questions](proposed/database-meta.md#open-questions) include
whether a shared adapter saves enough work to justify a standard.
