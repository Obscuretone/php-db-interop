<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface SqlStateProviderInterface
{
    public function sqlState(\Throwable $failure): ?string;
}
