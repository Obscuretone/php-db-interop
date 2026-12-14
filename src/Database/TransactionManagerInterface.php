<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface TransactionManagerInterface
{
    /**
     * @template T
     * @param \Closure(ConnectionInterface): T $work
     * @return T
     */
    public function transactional(\Closure $work): mixed;
}
