<?php

declare(strict_types=1);

namespace Obscuretone\Database;

interface ConnectionProviderInterface
{
    /**
     * @template T
     * @param \Closure(ConnectionInterface): T $work
     * @return T
     */
    public function withConnection(\Closure $work): mixed;
}
