<?php

declare(strict_types=1);

namespace DatabaseExample;

use Closure;
use LogicException;
use Obscuretone\Database\ResultInterface;
use Obscuretone\Database\StatementInterface;

final class Statement implements StatementInterface
{
    private ?Result $current = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly Sql $sql,
        private ?Closure $run,
    ) {
    }

    private function run(array $parameters): Cursor
    {
        $this->connection->checkIdle();
        $run = $this->run ?? throw new LogicException('Closed statement.');
        return $run($this->sql->values($parameters));
    }

    public function query(array $parameters = []): ResultInterface
    {
        $cursor = $this->run($parameters);
        if (!$cursor->labels) {
            ($cursor->release)();
            throw new LogicException('query() expects a result set. The command has already run.');
        }
        $result = new Result($this->connection, $cursor, function (): void {
            $this->current = null;
            $this->connection->track(null);
        });
        $this->connection->track($result);
        return $this->current = $result;
    }

    public function execute(array $parameters = []): ?int
    {
        $cursor = $this->run($parameters);
        ($cursor->release)();
        if ($cursor->labels) {
            throw new LogicException('Use query() for statements returning rows. The command has already run.');
        }
        return $cursor->affected;
    }

    public function close(): void
    {
        if ($this->run !== null) {
            $this->connection->check();
            $this->run = null;
            $this->current?->close();
        }
    }
}
