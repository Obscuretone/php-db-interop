<?php

declare(strict_types=1);

namespace Lab;

use Closure;
use Fiber;
use LogicException;
use Obscuretone\Transaction\Outcome;
use Obscuretone\Transaction\TransactionCompletionInterface;
use PDO;
use PDOException;
use PgSql\Connection;
use RuntimeException;
use Throwable;

final class Uncertain extends RuntimeException
{
}

final class CommitRejected extends RuntimeException
{
}

final class DuplicatePost extends RuntimeException
{
}

/** The only object handed to a library. */
final readonly class Handle implements TransactionCompletionInterface
{
    public function __construct(private Closure $register)
    {
    }

    public function onCompletion(Closure $observer): void
    {
        ($this->register)($observer);
    }
}

/**
 * A test owner for one attempt. Only the fixed posts workload is supported.
 * One physical connection per attempt, no pooling or external transaction control.
 */
final class CompletionTrial
{
    private PDO|Connection|null $writer;
    private readonly ?Fiber $task;
    private int $generation = 0;
    private bool $closing = false;
    /** @var list<array{int, int}> Generation and first registration index. */
    private array $frames = [[0, 0]];
    /** @var list<Closure> */
    private array $observers = [];
    /** @var array<int, true> */
    private array $discarded = [];

    public function __construct(Store $store, private readonly Closure $report)
    {
        $this->task = Fiber::getCurrent();
        if ($store->socket === null) {
            $this->writer = $store->connect();
            $this->writer->beginTransaction();
        } else {
            $this->writer = pg_connect(
                "host=$store->socket port=55432 dbname=$store->database user=phpdb_fixture connect_timeout=5",
                PGSQL_CONNECT_FORCE_NEW
            );
            $this->command('BEGIN');
        }
    }

    public function backendPid(): int
    {
        return pg_get_pid($this->writer);
    }

    private function assertActive(): void
    {
        if ($this->closing || Fiber::getCurrent() !== $this->task) {
            throw new LogicException('The attempt is closed or belongs to another task.');
        }
    }

    public function scope(): TransactionCompletionInterface
    {
        $this->assertActive();
        [$id] = end($this->frames);
        return new Handle(function (Closure $observer) use ($id): void {
            $this->assertActive();
            if (end($this->frames)[0] !== $id) {
                throw new LogicException('Suspended or expired scope.');
            }
            $this->observers[] = $observer;
        });
    }

    public function insert(int $id): void
    {
        $this->assertActive();
        $this->command("INSERT INTO posts (id) VALUES ($id)");
    }

    public function savepoint(): void
    {
        $this->assertActive();
        $this->boundary('SAVEPOINT s' . count($this->frames));
        $this->frames[] = [++$this->generation, count($this->observers)];
    }

    public function withinSavepoint(Closure $work): void
    {
        $this->savepoint();
        try {
            $work($this->scope());
        } catch (Throwable $cause) {
            $this->rollbackTo();
            $this->release();
            throw $cause;
        }
        $this->release();
    }

    public function rollbackTo(): void
    {
        $depth = $this->childDepth();
        $this->boundary("ROLLBACK TO SAVEPOINT s$depth");
        [, $start] = $this->frames[$depth];
        // Released descendants are still in the original registration list.
        for ($i = $start; $i < count($this->observers); ++$i) {
            $this->discarded[$i] = true;
        }
        $this->frames[$depth] = [++$this->generation, count($this->observers)];
    }

    public function release(): void
    {
        $depth = $this->childDepth();
        $this->boundary("RELEASE SAVEPOINT s$depth");
        array_pop($this->frames);
    }

    private function childDepth(): int
    {
        $this->assertActive();
        $depth = count($this->frames) - 1;
        return $depth ?: throw new LogicException('No current savepoint.');
    }

    private function boundary(string $sql): void
    {
        try {
            $this->command($sql);
        } catch (Throwable $error) {
            $this->rollback($error);
        }
    }

    public function commit(): void
    {
        $this->assertActive();
        $this->closing = true;
        try {
            if ($this->writer instanceof PDO) {
                if (!$this->writer->commit()) {
                    throw new RuntimeException('SQLite commit failed.');
                }
                $result = Outcome::Committed;
            } else {
                $result = match ($this->command('COMMIT')) {
                    'COMMIT' => Outcome::Committed,
                    'ROLLBACK' => Outcome::RolledBack,
                    default => throw new RuntimeException('Unexpected command tag.'),
                };
            }
        } catch (Throwable $error) {
            if ($this->writer instanceof PDO && $this->writer->inTransaction()) {
                $this->abort($error);
            }
            $this->deliver(Outcome::Unknown);
            throw new Uncertain('Commit could not be confirmed.', previous: $error);
        }

        $this->deliver($result);
        if ($result === Outcome::RolledBack) {
            throw new CommitRejected('The server returned ROLLBACK to COMMIT.');
        }
    }

    public function rollback(?Throwable $cause = null): void
    {
        $this->assertActive();
        $this->closing = true;
        $this->abort($cause);
    }

    private function abort(?Throwable $cause): void
    {
        try {
            $confirmed = $this->writer instanceof PDO
                ? $this->writer->rollBack()
                : $this->command('ROLLBACK') === 'ROLLBACK';
            if (!$confirmed) {
                throw new RuntimeException('Rollback not confirmed.');
            }
        } catch (Throwable $failure) {
            $this->deliver(Outcome::Unknown);
            throw new Uncertain('Rollback could not be confirmed.', previous: $cause ?? $failure);
        }
        $this->deliver(Outcome::RolledBack);
        if ($cause !== null) {
            throw $cause;
        }
    }

    private function deliver(Outcome $root): void
    {
        $this->writer = null;
        $this->frames = [];
        $observers = $this->observers;
        $this->observers = [];
        foreach ($observers as $index => $observer) {
            try {
                $observer(isset($this->discarded[$index]) ? Outcome::RolledBack : $root);
            } catch (Throwable $error) {
                try {
                    ($this->report)($error);
                } catch (Throwable) {
                    // The fixture deliberately tests a failing reporter.
                }
            }
        }
    }

    private function command(string $sql): string
    {
        if ($this->writer instanceof PDO) {
            try {
                $this->writer->exec($sql);
                return '';
            } catch (PDOException $error) {
                // The fixture table has just one constraint, its primary key.
                if ($error->getCode() === '23000') {
                    throw new DuplicatePost(previous: $error);
                }
                throw $error;
            }
        }

        $db = $this->writer;
        if (!pg_send_query($db, $sql) || !($reply = pg_get_result($db)) || pg_get_result($db)) {
            throw new RuntimeException('Expected one PostgreSQL reply. ' . pg_last_error($db));
        }
        if (pg_result_status($reply) !== PGSQL_COMMAND_OK) {
            if (pg_result_error_field($reply, PGSQL_DIAG_SQLSTATE) === '23505') {
                throw new DuplicatePost(pg_result_error($reply));
            }
            throw new RuntimeException(pg_result_error($reply));
        }
        return pg_result_status($reply, PGSQL_STATUS_STRING);
    }
}
