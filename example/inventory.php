<?php

declare(strict_types=1);

use DatabaseExample\Inventory;
use DatabaseExample\Provider;
use Obscuretone\Database\ConnectionInterface;

use function DatabaseExample\lowStock;

require_once __DIR__ . '/database-autoload.php';
require_once __DIR__ . '/stock-report.php';

$provider = new Provider(static fn () => new PDO('sqlite::memory:'));
$provider->withConnection(static function (ConnectionInterface $db): void {
    $db->execute('CREATE TABLE inventory (sku VARCHAR(64) PRIMARY KEY, stock INTEGER NOT NULL CHECK (stock >= 0))');
    $inventory = new Inventory($db);
    $inventory->import([['cable', 5], ['hub', 12], ['mouse', 2]]);

    echo $inventory->reserve('cable', 3) ? "Reserved 3 cables\n" : "Unavailable\n";
    echo $inventory->reserve('cable', 3) ? "Reserved 3 cables\n" : "Insufficient stock\n";

    foreach (lowStock($db, 4) as $item) {
        printf("%s  %d\n", $item['sku'], $item['stock']);
    }
});
