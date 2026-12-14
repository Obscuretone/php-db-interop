<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface StatementInterface
{
    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function query(array $parameters = []): ResultInterface;

    /** @param array<int|string, null|bool|int|float|string|Binary> $parameters */
    public function execute(array $parameters = []): ?int;

    public function close(): void;
}
