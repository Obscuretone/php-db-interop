<?php

declare(strict_types=1);

use Cake\Database\Connection as CakeConnection;
use Cake\Database\Driver\Sqlite;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\SQLiteConnection;

require __DIR__ . '/../vendor/autoload.php';

function connection(
    string $framework,
    string $name,
    string $path,
    DatabaseTransactionsManager $manager,
): CakeConnection|SQLiteConnection
{
    if ($framework === 'CakePHP') {
        return (new CakeConnection(['driver' => Sqlite::class, 'database' => $path]))->enableSavePoints();
    }

    // Laravel's DatabaseManager attaches the same manager to each named connection.
    $db = new SQLiteConnection(new PDO('sqlite:' . $path, options: [PDO::ATTR_TIMEOUT => 0]), $path, '', ['name' => $name]);
    $db->setTransactionManager($manager);
    return $db;
}

function begin(CakeConnection|SQLiteConnection $db): void
{
    if ($db instanceof CakeConnection) {
        $db->begin();
    } else {
        $db->beginTransaction();
    }
}

function write(CakeConnection|SQLiteConnection $db, string $sql): void
{
    if ($db instanceof CakeConnection) {
        $db->execute($sql);
    } else {
        $db->statement($sql);
    }
}

function countRows(CakeConnection|SQLiteConnection $db, string $select): int
{
    if ($db instanceof CakeConnection) {
        $row = $db->execute($select)->fetch('assoc');
        return (int) $row['total'];
    }
    return (int) $db->selectOne($select)->total;
}

function check(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(sprintf('Expected %s, got %s', json_encode($expected), json_encode($actual)));
    }
}

function withConnections(string $framework, Closure $scenario): void
{
    $path = tempnam(sys_get_temp_dir(), 'phpdb-hooks-');
    if ($path === false) {
        throw new RuntimeException('Could not create the commit-hook fixture database.');
    }

    try {
        $manager = new DatabaseTransactionsManager();
        $db = connection($framework, 'orders', $path, $manager);
        $other = connection($framework, 'billing', $path, $manager);
        $scenario($db, $other);
    } finally {
        unset($db, $other, $manager);
        unlink($path);
    }
}
