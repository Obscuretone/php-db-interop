<?php

declare(strict_types=1);

namespace DatabaseExample;

use RuntimeException;

/** A local exception for ext-pgsql, which otherwise exposes errors on a result. */
final class PgFailure extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $state)
    {
        parent::__construct($message);
    }
}
