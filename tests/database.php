<?php

declare(strict_types=1);

namespace Lab;

use DatabaseExample\Catalog;
use DatabaseExample\Diagnostics;
use DatabaseExample\Inventory;
use DatabaseExample\Provider;
use Doctrine\DBAL\DriverManager;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Obscuretone\Database\Binary;
use Obscuretone\Database\ConnectionInterface;
use PDO;
use RuntimeException;
use Throwable;

use function DatabaseExample\lowStock;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../example/stock-report.php';
require __DIR__ . '/Store.php';

/** Materialize only this small test result. Always release an interrupted read. */
function readRows(ConnectionInterface $db, string $sql, array $params = []): array
{
    $rows = $db->query($sql, $params);
    try {
        return iterator_to_array($rows, false);
    } finally {
        $rows->close();
    }
}

function exerciseDatabase(PDO $reader, string $dialect, string $driver, object $handle): void
{
    $provider = new Provider(static fn () => $handle);
    $pass = static function (string $what) use ($driver): void {
        printf("PASS  Database  %-18s  %s\n", $driver, $what);
    };
    $provider->withConnection(static function (ConnectionInterface $db) use ($reader, $dialect, $pass, $handle): void {
        same($dialect, $db->dialect());
        $db->execute('CREATE TABLE inventory (
            sku VARCHAR(64) NOT NULL PRIMARY KEY, stock INTEGER NOT NULL CHECK (stock >= 0)
        )');
        $inventory = new Inventory($db);
        $inventory->import([['cable', 5], ['hub', 12], ['mouse', 2]]);
        same(true, $inventory->reserve('cable', 3));
        same(false, $inventory->reserve('cable', 3));
        same(false, $inventory->reserve('missing', 1));
        $report = lowStock($db, 4);
        same(['cable', 'mouse'], array_column($report, 'sku'));
        same([2, 2], array_map('intval', array_column($report, 'stock')));
        same(2, (int) $reader->query("SELECT stock FROM inventory WHERE sku = 'cable'")->fetchColumn());
        $pass('same import, conditional write, independent read and ordered report');

        $unchanged = $db->execute('UPDATE inventory SET stock = stock WHERE sku = ?', ['hub']);
        same($dialect === 'mysql' ? 0 : 1, $unchanged);
        same(12, (int) $reader->query("SELECT stock FROM inventory WHERE sku = 'hub'")->fetchColumn());
        $pass("unchanged UPDATE reports $unchanged on this driver configuration");

        // Result shape is only known after execution on some drivers.
        raises(LogicException::class, fn () => $db->query('UPDATE inventory SET stock = stock + 1 WHERE sku = ?', ['hub']));
        same(13, (int) $reader->query("SELECT stock FROM inventory WHERE sku = 'hub'")->fetchColumn());
        same(1, $db->execute('UPDATE inventory SET stock = 12 WHERE sku = ?', ['hub']));
        raises(LogicException::class, fn () => $db->execute('SELECT stock FROM inventory'));
        $pass('wrong execution method throws without replaying an applied write');

        $insert = $db->prepare('INSERT INTO inventory (sku, stock) VALUES (:sku, :qty)');
        same(1, $insert->execute(['qty' => 0, 'sku' => "Jack's ? :qty ✓"]));
        same(1, $insert->execute(['sku' => 'zero', 'qty' => 0]));
        raises(InvalidArgumentException::class, fn () => $insert->execute(['sku' => 'missing']));
        raises(InvalidArgumentException::class, fn () => $insert->execute(['sku' => 'extra', 'qty' => 1, 'x' => 'x']));
        $insert->close();
        $insert->close();
        raises(LogicException::class, fn () => $insert->execute(['sku' => 'stale', 'qty' => 4]));
        same(5, (int) $reader->query('SELECT COUNT(*) FROM inventory')->fetchColumn());
        same(1, $db->execute('DELETE FROM inventory WHERE sku = ?', ["Jack's ? :qty ✓"]));
        same(0, $db->execute('DELETE FROM inventory WHERE sku = ?', ["Jack's ? :qty ✓"]));
        $pass('fresh bindings, reordered names, text round trip, known zero and closed statement');

        $check = $db->prepare("SELECT sku, '? '' :skip' AS literal FROM inventory
            /* ignore ? and :missing */ WHERE sku = ? -- :comment ?\n ORDER BY sku");
        $result = $check->query(['none']);
        same(['sku', 'literal'], $result->columns());
        same(null, $result->fetch());
        same(null, $result->fetchNumeric());
        $result = $check->query(['hub']);
        same(['sku' => 'hub', 'literal' => "? ' :skip"], $result->fetch());
        same(null, $result->fetch());
        $pass('empty result metadata, quoted markers, comments and prepared query reuse');

        foreach ([
            ['SELECT ? AS v', []], ['SELECT ? AS v', [1 => 4]], ['SELECT ? AS v', [[42]]],
            ['SELECT ? AS v', [NAN]], ['SELECT ? AS v', [INF]], ['SELECT ? AS v', ["a\0b"]],
            ['SELECT ? AS v', ["\xff"]], ['SELECT ? AS v', [new \stdClass()]],
            ['SELECT ? AS v, :x AS w', [1, 'x' => 2]], ['SELECT :x AS v', [':x' => 2]],
            ['SELECT 1; SELECT 2', []], ['SELECT ?1', [1]], ['SELECT 1', ['surplus']],
        ] as [$sql, $values]) {
            raises(InvalidArgumentException::class, fn () => $db->query($sql, $values));
        }
        $pass('malformed bindings and unsupported SQL never turn into a fallback query');

        $sql = 'SELECT a.sku, b.sku FROM inventory a, inventory b WHERE a.sku = ? AND b.sku = ?';
        $duplicate = $db->query($sql, ['cable', 'hub']);
        same(['sku', 'sku'], $duplicate->columns());
        raises(LogicException::class, $duplicate->fetch(...));
        same(['cable', 'hub'], $duplicate->fetchNumeric());
        same(null, $duplicate->fetchNumeric());
        $number = $db->query('SELECT sku AS ' . $db->quoteIdentifier('0') . ' FROM inventory WHERE sku = ?', ['zero']);
        raises(LogicException::class, $number->fetch(...));
        same(['zero'], $number->fetchNumeric());
        $number->close();
        $pass('ambiguous associative labels preserve both values for numeric fetch');

        $open = $db->query('SELECT sku FROM inventory ORDER BY sku');
        foreach ($open as $row) {
            same('cable', $row['sku']);
            break;
        }
        raises(LogicException::class, fn () => $db->execute('DELETE FROM inventory'));
        raises(LogicException::class, fn () => $check->query(['zero']));
        $open->close();
        $open->close();
        raises(LogicException::class, $open->fetch(...));
        $row = $check->query(['zero']);
        $check->close();
        raises(LogicException::class, $row->fetch(...));
        same([['sku' => 'hub']], readRows($db, 'SELECT sku FROM inventory WHERE sku = ?', ['hub']));
        $pass('early exit, busy connection, explicit close, statement close and next command');

        $label = 'a.b " ` label ? :name';
        $quoted = $db->quoteIdentifier($label);
        same([[$label => 'hub']], readRows($db, "SELECT sku AS $quoted FROM inventory WHERE sku = ?", ['hub']));
        raises(InvalidArgumentException::class, fn () => $db->quoteIdentifier(''));
        raises(InvalidArgumentException::class, fn () => $db->quoteIdentifier("invalid\0name"));
        $pass('single-component identifier quoting preserves dots and embedded quotes');

        $bytes = $db->dialect() === 'postgresql' ? 'BYTEA' : 'BLOB';
        $db->execute("CREATE TABLE samples (
            id BIGINT NOT NULL PRIMARY KEY, active BOOLEAN NOT NULL, reading DOUBLE PRECISION NOT NULL,
            exact_text TEXT NOT NULL, note TEXT, payload $bytes NOT NULL
        )");
        $add = $db->prepare('INSERT INTO samples VALUES (?, ?, ?, ?, ?, ?)');
        $amount = '12345678901234567890.000000000000000017';
        $raw = "\0A\xff\\\0";
        $add->execute([1, false, 1.25, $amount, null, new Binary($raw)]);
        $add->execute([2, true, 0.0, '0.00', '', new Binary('')]);
        $sample = readRows($db, 'SELECT * FROM samples ORDER BY id');
        same($amount, $sample[0]['exact_text']);
        same(1.25, (float) $sample[0]['reading']);
        same($raw, $sample[0]['payload']);
        same('', $sample[1]['payload']);
        same(null, $sample[0]['note']);
        same('', $sample[1]['note']);
        same(2, (int) readRows($db, 'SELECT id FROM samples WHERE active = ?', [true])[0]['id']);
        same(1, (int) readRows($db, 'SELECT id FROM samples WHERE active = ?', [false])[0]['id']);
        same([['note' => null]], readRows($db, 'SELECT note FROM samples WHERE id = ?', [1]));
        $pass('binary bytes, empty bytes, exact decimal text, booleans, floats and SQL NULL');

        $precision = ini_set('serialize_precision', '3');
        try {
            $add->execute([9007199254740993, true, 1.2345678, '1.00', 'wide', new Binary($raw)]);
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }
        $wide = readRows($db, 'SELECT id, reading FROM samples WHERE note = ?', ['wide']);
        same('9007199254740993', (string) $wide[0]['id']);
        same(1.2345678, (float) $wide[0]['reading']);
        $pass('wide integer and double precision survive reduced PHP serialization precision');

        $identity = match ($dialect) {
            'sqlite' => 'INTEGER PRIMARY KEY',
            'postgresql' => 'INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY',
            'mysql' => 'INTEGER AUTO_INCREMENT PRIMARY KEY',
        };
        $db->execute("CREATE TABLE receipts (id $identity, sku VARCHAR(64) NOT NULL)");
        if ($dialect === 'mysql') {
            $db->execute('INSERT INTO receipts (sku) VALUES (?)', ['hub']);
            $generated = readRows($db, 'SELECT LAST_INSERT_ID() AS id');
        } else {
            $generated = readRows($db, 'INSERT INTO receipts (sku) VALUES (?) RETURNING id', ['hub']);
        }
        same(1, (int) $generated[0]['id']);
        same(1, (int) $reader->query('SELECT COUNT(*) FROM receipts')->fetchColumn());
        $pass('generated key on the same session, one physical insert');

        $db->execute('CREATE TABLE allocations (
            sku VARCHAR(64) NOT NULL, depot VARCHAR(64) NOT NULL, PRIMARY KEY(depot, sku)
        )');
        $catalog = new Catalog($db);
        same(true, in_array('inventory', $catalog->tables(), true));
        same([], $catalog->columns('absent'));
        [$sku, $stock] = $catalog->columns('inventory');
        same('sku', $sku->name);
        same(1, $sku->primaryKeyPosition);
        same(false, $stock->nullable);
        same(null, $stock->primaryKeyPosition);
        same(true, $stock->nativeType !== '');
        [$sku, $depot] = $catalog->columns('allocations');
        same([2, 1], [$sku->primaryKeyPosition, $depot->primaryKeyPosition]);
        $pass('schema discovery, column order, nullability and composite key order');

        $failure = raises(Throwable::class, fn () => $db->execute('INSERT INTO inventory VALUES (?, ?)', ['hub', 5]));
        $diagnostics = new Diagnostics();
        same($dialect === 'postgresql' ? '23505' : '23000', $diagnostics->sqlState($failure));
        same(null, $diagnostics->sqlState(new RuntimeException('application failure')));
        same(12, (int) readRows($db, 'SELECT stock FROM inventory WHERE sku = ?', ['hub'])[0]['stock']);
        $pass('native duplicate diagnostics, no automatic replay, usable next query');

        $wrongTask = new Fiber(fn () => $db->query('SELECT sku FROM inventory'));
        raises(LogicException::class, fn () => $wrongTask->start());
        $other = new Provider(static fn () => $handle);
        raises(LogicException::class, fn () => $other->withConnection(fn ($second) => $second->query('SELECT 1')));
        $pass('cross-fiber use and overlapping leases of the same handle rejected');
    });

    [$db, $stmt, $result] = $provider->withConnection(static function (ConnectionInterface $db): array {
        $stmt = $db->prepare('SELECT sku FROM inventory');
        return [$db, $stmt, $stmt->query()];
    });
    raises(LogicException::class, fn () => $db->query('SELECT 1'));
    raises(LogicException::class, $stmt->query(...));
    raises(LogicException::class, $result->fetch(...));
    $result->close();
    $stmt->close();
    same(4, $provider->withConnection(fn ($next) => count(readRows($next, 'SELECT sku FROM inventory'))));
    $pass('expired handles and a healthy subsequent lease');

    $provider->withConnection(static function (ConnectionInterface $db): void {
        foreach (['allocations', 'receipts', 'samples', 'inventory'] as $table) {
            $db->execute('DROP TABLE ' . $db->quoteIdentifier($table));
        }
    });
}

if (($argv[1] ?? null) === '--mysql') {
    $dir = $argv[2] ?? '';
    if (!preg_match('~^/tmp/phpdb-my\.[a-zA-Z0-9]+$~D', $dir) || !is_file("$dir/.fixture")
        || !is_file("$dir/server.pid") || !file_exists("$dir/mysql.sock")) {
        throw new LogicException('Use the disposable MySQL launcher.');
    }
    $path = "$dir/mysql.sock";
    $prefix = "mysql:unix_socket=$path;charset=utf8mb4";
    $reader = new PDO($prefix, 'root');
    $name = 'lab_' . bin2hex(random_bytes(6));
    $reader->exec("CREATE DATABASE $name");
    $reader->exec("USE $name");
    $options = [PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false];
    $pdo = new PDO("$prefix;dbname=$name", 'root', '', $options);
    exerciseDatabase($reader, 'mysql', 'pdo_mysql', $pdo);
    $dbal = DriverManager::getConnection([
        'driver' => 'pdo_mysql', 'unix_socket' => $path, 'user' => 'root',
        'dbname' => $name, 'charset' => 'utf8mb4', 'driverOptions' => $options,
    ]);
    exerciseDatabase($reader, 'mysql', 'DBAL pdo_mysql', $dbal);
    exit(0);
}

$socket = $argv[1] ?? null;
Store::run($socket, static function (Store $store): void {
    $pg = $store->socket !== null;
    $reader = $store->connect();
    $dialect = $pg ? 'postgresql' : 'sqlite';
    $driver = $pg ? 'pdo_pgsql' : 'pdo_sqlite';
    exerciseDatabase($reader, $dialect, $driver, $store->connect());
    exerciseDatabase($reader, $dialect, "DBAL $driver", DriverManager::getConnection($store->dbal($driver)));
    if ($pg) {
        exerciseDatabase($reader, $dialect, 'DBAL pgsql', DriverManager::getConnection($store->dbal('pgsql')));
        $native = pg_connect(
            "host=$store->socket port=55432 dbname=$store->database user=phpdb_fixture",
            PGSQL_CONNECT_FORCE_NEW
        );
        exerciseDatabase($reader, $dialect, 'ext-pgsql', $native);
        pg_close($native);
    }
});
