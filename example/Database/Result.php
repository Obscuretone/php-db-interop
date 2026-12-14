<?php

declare(strict_types=1);

namespace DatabaseExample;

use Closure;
use LogicException;
use Obscuretone\Database\ResultInterface;
use RuntimeException;
use Throwable;
use Traversable;

final class Result implements ResultInterface
{
    private readonly array $labels;
    private readonly bool $canMap;
    private bool $exhausted = false;

    public function __construct(
        private readonly Connection $connection,
        private ?Cursor $cursor,
        private ?Closure $detach,
    ) {
        $this->labels = $cursor->labels;
        // PHP silently casts some string keys to integers and drops duplicate keys.
        $this->canMap = array_keys(array_fill_keys($this->labels, true)) === $this->labels;
    }

    public function columns(): array
    {
        return $this->labels;
    }

    public function fetch(): ?array
    {
        if (!$this->canMap) {
            throw new LogicException('Use unique, nonnumeric aliases or fetchNumeric().');
        }
        $row = $this->fetchNumeric();
        return $row === null ? null : array_combine($this->labels, $row);
    }

    public function fetchNumeric(): ?array
    {
        if ($this->exhausted) {
            return null;
        }
        $this->connection->check();
        $cursor = $this->cursor ?? throw new LogicException('Closed result.');
        try {
            $row = ($cursor->next)();
            if ($row === false) {
                $this->exhausted = true;
                $this->close();
                return null;
            }
            foreach ($row as $i => $value) {
                if (is_resource($value)) {
                    $bytes = stream_get_contents($value);
                    if ($bytes === false) {
                        throw new RuntimeException('Could not read binary column.');
                    }
                    $row[$i] = $bytes;
                }
            }
            return $row;
        } catch (Throwable $failure) {
            try {
                $this->close();
            } finally {
                throw $failure;
            }
        }
    }

    public function getIterator(): Traversable
    {
        while (($row = $this->fetch()) !== null) {
            yield $row;
        }
    }

    public function close(): void
    {
        if ($this->cursor === null) {
            return;
        }
        $this->connection->check();
        $cursor = $this->cursor;
        $this->cursor = null;
        try {
            ($cursor->release)();
        } finally {
            ($this->detach)();
            $this->detach = null;
        }
    }
}
