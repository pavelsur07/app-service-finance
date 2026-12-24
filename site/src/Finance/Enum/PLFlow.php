<?php

declare(strict_types=1);

namespace App\Finance\Enum;

use App\Cash\Enum\Transaction\CashDirection;

enum PLFlow: string
{
    case INCOME = 'INCOME';
    case EXPENSE = 'EXPENSE';
    case NONE = 'NONE';

    public function isRefundFor(CashDirection $direction): bool
    {
        return match ($this) {
            self::EXPENSE => CashDirection::INFLOW === $direction,
            self::INCOME => CashDirection::OUTFLOW === $direction,
            self::NONE => false,
        };
    }
}
