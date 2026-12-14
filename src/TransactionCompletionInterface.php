<?php

declare(strict_types=1);

namespace Obscuretone\Transaction;

interface TransactionCompletionInterface
{
    /**
     * Register once for the outcome of the work in this scope.
     *
     * @param \Closure(Outcome): void $observer
     * @throws \Throwable If the registration is rejected.
     */
    public function onCompletion(\Closure $observer): void;
}
