# PHP Database Interoperability

A proposed PSR for running SQL from reusable PHP libraries. The application chooses the driver and provides a connection. The library uses the same API to bind parameters, read rows and write data.

[Specification](proposed/database.md) · [Design decisions](proposed/database-meta.md) · [Quick start](#quick-start) · [Driver tests](docs/database-tests.md)

**Status** · Independent pre-draft with working adapters. It hasn’t been submitted to PHP-FIG.

## Usage

An inventory report can run on a PDO connection, a Doctrine DBAL connection or a native PostgreSQL connection.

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

[The inventory example](example/Database/Inventory.php) uses `prepare()` to import products and `execute()` to reserve stock. The update checks the available quantity in SQL so two orders can’t both claim the last item.

## Quick start

Run the [demo](example/inventory.php) with PHP 8.4 and PDO SQLite. It uses an in-memory database and needs no Composer dependencies.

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

## What the proposal covers

| Task | API |
| --- | --- |
| Supply a connection to a request or worker | [Connection provider](src/Database/ConnectionProviderInterface.php) |
| Run SQL, bind values and quote identifiers | [Connection](src/Database/ConnectionInterface.php) and [prepared statement](src/Database/StatementInterface.php) |
| Iterate rows, inspect column labels and release a cursor | [Result](src/Database/ResultInterface.php) |
| Discover tables and columns, inspect driver errors or group writes | [Optional interfaces](proposed/database.md#7-optional-interfaces) |

The database still defines SQL syntax, types and generated keys. The [integration guide](docs/database-usage.md) covers those differences, including how to borrow a framework’s writer. [Transaction completion](docs/completion-example.md) is a separate experiment.

## Tests

```sh
composer install
composer test:database
```

The default database suite runs on SQLite. The [test matrix](docs/database-tests.md) includes PostgreSQL and MySQL setup, the shared scenarios and the limits of each adapter.
