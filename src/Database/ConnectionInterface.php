<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface ConnectionInterface
{
    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function query(string $sql, array $parameters = []): ResultInterface;

    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function execute(string $sql, array $parameters = []): ?int;

    public function prepare(string $sql): StatementInterface;

    public function dialect(): string;

    public function quoteIdentifier(string $name): string;
}
