<?php

declare(strict_types=1);

namespace DatabaseExample;

use Doctrine\DBAL\Connection as Dbal;
use Fiber;
use InvalidArgumentException;
use LogicException;
use Obscuretone\Database\ConnectionInterface;
use Obscuretone\Database\ResultInterface;
use Obscuretone\Database\StatementInterface;
use PDO;
use PgSql\Connection as Pg;
use WeakMap;

/** Internal to the example provider. One connection has at most one open cursor. */
final class Connection implements ConnectionInterface
{
    private readonly ?Fiber $task;
    private readonly string $dialect;
    private ?Result $active = null;
    /** @var WeakMap<Statement, true> */
    private WeakMap $statements;

    public function __construct(private PDO|Dbal|Pg|null $driver)
    {
        $this->task = Fiber::getCurrent();
        $this->dialect = Drivers::dialect($driver);
        $this->statements = new WeakMap();
    }

    public function dialect(): string
    {
        $this->check();
        return $this->dialect;
    }

    public function quoteIdentifier(string $name): string
    {
        $this->check();
        if ($name === '' || str_contains($name, "\0") || !preg_match('//u', $name)) {
            throw new InvalidArgumentException('Expected one nonempty identifier.');
        }
        $quote = $this->dialect === 'mysql' ? '`' : '"';
        return $quote . str_replace($quote, $quote . $quote, $name) . $quote;
    }

    public function query(string $sql, array $parameters = []): ResultInterface
    {
        return $this->prepare($sql)->query($parameters);
    }

    public function execute(string $sql, array $parameters = []): ?int
    {
        return $this->prepare($sql)->execute($parameters);
    }

    public function prepare(string $sql): StatementInterface
    {
        $this->checkIdle();
        $plan = Sql::parse($sql, $this->dialect);
        $statement = new Statement($this, $plan, Drivers::prepare($this->driver, $plan));
        $this->statements[$statement] = true;
        return $statement;
    }

    public function check(): void
    {
        if ($this->driver === null || $this->task !== Fiber::getCurrent()) {
            throw new LogicException('Expired connection or foreign task.');
        }
    }

    public function checkIdle(): void
    {
        $this->check();
        if ($this->active !== null) {
            throw new LogicException('Consume or close the current result before issuing another command.');
        }
    }

    public function track(?Result $result): void
    {
        $this->active = $result;
    }

    public function end(): void
    {
        $this->check();
        try {
            $this->active?->close();
        } finally {
            foreach ($this->statements as $statement => $_) {
                $statement->close();
            }
            $this->driver = null;
        }
    }
}
