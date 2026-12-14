<?php

declare(strict_types=1);

use Cake\Database\Connection as CakeConnection;
use Illuminate\Database\SQLiteConnection;

final class CommitUnconfirmed extends RuntimeException
{
}

final class TransactionHooks
{
    /** @var list<Closure> */
    public array $callbacks = [];
}

/**
 * Fixture for a cooperating host. Application code calls run() and savepoint().
 * Library code receives only the registration callback. The work must leave
 * transaction control to the host and use the host's connection for its writes.
 */
final class OwnedTransaction
{
    private ?TransactionHooks $current = null;
    private bool $quarantined = false;

    public function __construct(private readonly CakeConnection|SQLiteConnection $db)
    {
    }

    /** @return array{value: mixed, callbackErrors: list<Throwable>} */
    public function run(Closure $work): array
    {
        $tracked = $this->db instanceof CakeConnection
            ? $this->db->inTransaction()
            : $this->db->transactionLevel() > 0;
        if ($this->quarantined || $this->current !== null || $tracked || $this->driverInTransaction()) {
            throw new LogicException('This runner requires a fresh root transaction on its connection.');
        }

        [$value, $callbacks] = $this->within($work);
        $errors = [];
        foreach ($callbacks as $callback) {
            try {
                $callback();
            } catch (Throwable $error) {
                $errors[] = $error;
            }
        }
        return ['value' => $value, 'callbackErrors' => $errors];
    }

    public function savepoint(Closure $work): mixed
    {
        $outer = $this->current;
        if ($outer === null || $this->quarantined) {
            throw new LogicException('A savepoint requires a transaction owned by this runner.');
        }
        if ($this->db instanceof CakeConnection && !$this->db->isSavePointsEnabled()) {
            throw new LogicException('Enable savepoints before using a nested scope.');
        }

        [$value, $callbacks] = $this->within($work);
        array_push($outer->callbacks, ...$callbacks);
        return $value;
    }

    /** @return array{mixed, list<Closure>} */
    private function within(Closure $work): array
    {
        $outer = $this->current;
        $frame = new TransactionHooks();
        $this->current = $frame;

        try {
            try {
                begin($this->db);
            } catch (Throwable $error) {
                $this->quarantined = true;
                throw $error;
            }
            try {
                $value = $work(function (Closure $callback) use ($frame): void {
                    if ($this->current !== $frame || $this->quarantined) {
                        throw new LogicException('The registration scope is inactive.');
                    }
                    $frame->callbacks[] = $callback;
                });
            } catch (Throwable $error) {
                if (!$this->quarantined) {
                    try {
                        if (!$this->driverInTransaction() || $this->db->rollBack() === false) {
                            throw new RuntimeException('Rollback could not be confirmed.');
                        }
                    } catch (Throwable $rollbackError) {
                        $this->quarantined = true;
                        throw new RuntimeException($rollbackError->getMessage(), previous: $error);
                    }
                }
                throw $error;
            }

            try {
                if ($this->quarantined || !$this->driverInTransaction() || $this->db->commit() === false) {
                    throw new RuntimeException('The transaction ended outside the runner or the driver rejected commit.');
                }
                if ($this->driverInTransaction() !== ($outer !== null)) {
                    throw new RuntimeException('Unexpected driver state after commit.');
                }
            } catch (Throwable $error) {
                // The exception may come from a framework listener after durable commit.
                $this->quarantined = true;
                throw new CommitUnconfirmed('This runner cannot confirm the transaction outcome.', previous: $error);
            }
            return [$value, $frame->callbacks];
        } finally {
            $this->current = $outer;
            $frame->callbacks = [];
        }
    }

    private function driverInTransaction(): bool
    {
        return $this->db instanceof CakeConnection
            ? $this->db->getWriteDriver()->inTransaction()
            : $this->db->getPdo()->inTransaction();
    }
}
