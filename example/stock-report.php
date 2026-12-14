<?php

declare(strict_types=1);

namespace DatabaseExample;

use Obscuretone\Database\ConnectionInterface;

function lowStock(ConnectionInterface $db, int $limit): array
{
    $rows = $db->query(
        'SELECT sku, stock FROM inventory WHERE stock < ? ORDER BY sku',
        [$limit]
    );

    return iterator_to_array($rows, false);
}
