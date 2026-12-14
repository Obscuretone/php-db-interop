<?php

declare(strict_types=1);

namespace Obscuretone\Database;

final readonly class Column
{
    public function __construct(
        public string $name,
        public string $nativeType,
        public ?bool $nullable,
        public ?int $primaryKeyPosition,
    ) {
    }
}
