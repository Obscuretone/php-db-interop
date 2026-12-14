<?php

declare(strict_types=1);

namespace DatabaseExample;

use Doctrine\DBAL\Exception\DriverException;
use Obscuretone\Database\SqlStateProviderInterface;
use PDOException;
use Throwable;

final class Diagnostics implements SqlStateProviderInterface
{
    public function sqlState(Throwable $failure): ?string
    {
        do {
            $state = match (true) {
                $failure instanceof PDOException => $failure->errorInfo[0] ?? $failure->getCode(),
                $failure instanceof DriverException => $failure->getSQLState(),
                $failure instanceof PgFailure => $failure->state,
                default => null,
            };
            if (is_string($state) && preg_match('/^[A-Z0-9]{5}$/D', $state) && $state !== '00000') {
                return $state;
            }
        } while ($failure = $failure->getPrevious());

        return null;
    }
}
