<?php

declare(strict_types=1);

namespace Lab;

use DatabaseExample\Inventory;
use DatabaseExample\Provider;
use DatabaseExample\SQLiteTransactions;
use Illuminate\Database\SQLiteConnection;
use LogicException;
use Obscuretone\Database\ConnectionInterface;
use PDO;
use RuntimeException;
use Throwable;

use function DatabaseExample\lowStock;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../example/stock-report.php';
require __DIR__ . '/Store.php';

function warehouse(int $stock): PDO
{
    $db = new PDO('sqlite::memory:');
    $db->exec('CREATE TABLE inventory (sku TEXT PRIMARY KEY, stock INTEGER NOT NULL CHECK (stock >= 0))');
    $db->prepare('INSERT INTO inventory VALUES (?, ?)')->execute(['cable', $stock]);
    return $db;
}

$report = static fn (ConnectionInterface $db) => (int) lowStock($db, 1000)[0]['stock'];
$reserve = static fn (ConnectionInterface $db) => (new Inventory($db))->reserve('cable', 3);

// Two independent snapshots make the routing decision observable without timing or a replica server.
$host = new SQLiteConnection(warehouse(5), 'warehouse', '', ['sticky' => true]);
$host->setReadPdo(warehouse(12));
$writer = new Provider($host->getPdo(...));
$hostStock = static fn () => $host->selectOne('SELECT stock FROM inventory')->stock;
same(12, $hostStock());
same(2, $writer->withConnection(static function ($db) use ($reserve, $report): int {
    same(true, $reserve($db));
    return $report($db);
}));
same(12, $hostStock());
same(false, $host->hasModifiedRecords());
echo "PASS  Host  Illuminate selects the stale snapshot after a direct writer PDO update\n";

// A host binding for write operations must maintain the host's own routing policy.
$sticky = new Provider($host->getPdo(...), static function () use ($host): void {
    $host->recordsHaveBeenModified();
});
same(1, $sticky->withConnection(fn ($db) => $db->execute('UPDATE inventory SET stock = stock + ?', [2])));
same(4, $hostStock());
echo "PASS  Host  the host marks a writer lease and the next sticky read sees stock 4\n";

$tenant = 'east';
$stores = ['east' => warehouse(8), 'west' => warehouse(23)];
$opens = $returns = 0;
$jobs = new Provider(
    static function () use (&$tenant, &$opens, $stores): PDO {
        ++$opens;
        return $stores[$tenant];
    },
    static function (PDO $driver, ?Throwable $failure) use (&$returns): void {
        ++$returns;
    }
);
same(0, $opens);
$expired = $jobs->withConnection(static function ($db) use ($report) {
    same(8, $report($db));
    return $db->prepare('SELECT stock FROM inventory');
});
$tenant = 'west';
same(23, $jobs->withConnection($report));
raises(LogicException::class, $expired->query(...));
same([2, 2], [$opens, $returns]);
echo "PASS  Host  no eager open, two tenants, two releases and an expired prepared statement\n";

$original = new RuntimeException('Export interrupted.');
$seen = null;
$brokenRelease = new Provider(
    static fn () => $stores['west'],
    static function (PDO $driver, ?Throwable $failure) use (&$seen): void {
        $seen = $failure;
        throw new RuntimeException('Release also failed.');
    }
);
$interrupted = static function ($db) use ($original): void {
    foreach ($db->query('SELECT * FROM inventory') as $row) {
        throw $original;
    }
};
same($original, raises(RuntimeException::class, fn () => $brokenRelease->withConnection($interrupted)));
same($original, $seen);
same(23, $jobs->withConnection($report));
echo "PASS  Host  a failed export closes its cursor and preserves the application error\n";

$owner = new SQLiteTransactions($stores['east']);
same(true, $owner->transactional($reserve));
same(5, $owner->transactional($report));
$abort = static function ($db) use ($reserve, $original): void {
    $reserve($db);
    throw $original;
};
same($original, raises(RuntimeException::class, fn () => $owner->transactional($abort)));
same(5, $owner->transactional($report));
raises(LogicException::class, fn () => $owner->transactional(fn () => $owner->transactional($report)));
same(5, $owner->transactional($report));
echo "PASS  Host  optional transaction manager commits, rolls back, rejects nesting and remains usable\n";
