<?php

declare(strict_types=1);

namespace Obscuretone\Database;

final readonly class Binary
{
    public function __construct(public string $bytes)
    {
    }
}
