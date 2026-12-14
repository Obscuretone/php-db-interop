<?php

declare(strict_types=1);

namespace Obscuretone\Database;

/** @extends \IteratorAggregate<int, array<string, null|bool|int|float|string>> */
interface ResultInterface extends \IteratorAggregate
{
    /** @return list<string> */
    public function columns(): array;

    /** @return array<string, null|bool|int|float|string>|null */
    public function fetch(): ?array;

    /** @return list<null|bool|int|float|string>|null */
    public function fetchNumeric(): ?array;

    /** @return \Traversable<int, array<string, null|bool|int|float|string>> */
    public function getIterator(): \Traversable;

    public function close(): void;
}
