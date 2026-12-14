<?php

declare(strict_types=1);

namespace Publishing;

use Closure;
use Obscuretone\Transaction\Outcome;
use Obscuretone\Transaction\TransactionCompletionInterface;

function wakeAfterCommit(TransactionCompletionInterface $scope, Closure $wake): void
{
    $scope->onCompletion(static function (Outcome $result) use ($wake): void {
        if ($result === Outcome::Committed) {
            $wake();
        }
    });
}
