<?php

declare(strict_types=1);

namespace DatabaseExample;

use InvalidArgumentException;
use Obscuretone\Database\ConnectionInterface;
use RuntimeException;

/** Consumer code. No driver, schema inspector or transaction manager dependency. */
final readonly class Inventory
{
    public function __construct(private ConnectionInterface $db)
    {
    }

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
}
