<?php

declare(strict_types=1);

namespace DatabaseExample;

use Closure;
use InvalidArgumentException;
use LogicException;
use Obscuretone\Database\TransactionManagerInterface;
use PDO;
use RuntimeException;
use Throwable;

/** Optional root-only transaction owner. It never joins an existing transaction. */
final readonly class SQLiteTransactions implements TransactionManagerInterface
{
    public function __construct(private PDO $db)
    {
        if (Drivers::dialect($db) !== 'sqlite') {
            throw new InvalidArgumentException('Only the tested SQLite mode is supported.');
        }
    }

    public function transactional(Closure $work): mixed
    {
        if ($this->db->inTransaction()) {
            throw new LogicException('This owner only opens root transactions.');
        }
        $this->db->beginTransaction();
        try {
            $value = (new Provider(fn () => $this->db))->withConnection($work);
            if (!$this->db->commit()) {
                throw new RuntimeException('SQLite did not confirm commit.');
            }
            return $value;
        } catch (Throwable $failure) {
            if ($this->db->inTransaction()) {
                try {
                    $this->db->rollBack();
                } catch (Throwable $cleanup) {
                    throw new RuntimeException('Discard the connection. Rollback failed.', previous: $failure);
                }
            }
            throw $failure;
        }
    }
}
