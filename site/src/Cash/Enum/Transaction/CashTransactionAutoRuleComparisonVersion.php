<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashTransactionAutoRuleComparisonVersion: int
{
    case LEGACY = 1;
    case NORMALIZED = 2;
}
