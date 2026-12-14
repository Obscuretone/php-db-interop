<?php

declare(strict_types=1);

namespace DatabaseExample;

use Closure;

/** Driver primitives for one execution. Only Result is passed to a consumer. */
final readonly class Cursor
{
    public function __construct(
        public array $labels,
        public Closure $next,
        public Closure $release,
        public ?int $affected,
    ) {
    }
}
