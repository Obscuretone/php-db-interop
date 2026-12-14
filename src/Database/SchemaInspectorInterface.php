<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface SchemaInspectorInterface
{
    /** @return list<string> */
    public function tables(): array;

    /** @return list<Column> */
    public function columns(string $table): array;
}
