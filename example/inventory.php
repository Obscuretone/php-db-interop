<?php

declare(strict_types=1);

use DatabaseExample\Inventory;
use DatabaseExample\Provider;
use Doctrine\DBAL\DriverManager;
use Obscuretone\Database\ConnectionInterface;

use function DatabaseExample\lowStock;

require_once __DIR__ . '/stock-report.php';

$driver = $argv[1] ?? 'pdo';
if ($driver === 'dbal') {
    if (!is_file(__DIR__ . '/../vendor/autoload.php')) {
        fwrite(STDERR, "Run composer install before using the DBAL example.\n");
        exit(1);
    }
    require_once __DIR__ . '/../vendor/autoload.php';
} else {
    require_once __DIR__ . '/database-autoload.php';
}

$provider = match ($driver) {
    'pdo' => new Provider(static fn () => new PDO('sqlite::memory:')),
    'dbal' => new Provider(static fn () => DriverManager::getConnection([
        'driver' => 'pdo_sqlite',
        'memory' => true,
    ])),
    default => throw new InvalidArgumentException('Use pdo or dbal.'),
};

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
