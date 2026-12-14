<?php

declare(strict_types=1);

namespace Obscuretone\Transaction;

enum Outcome
{
    case Committed;
    case RolledBack;
    case Unknown;
}
