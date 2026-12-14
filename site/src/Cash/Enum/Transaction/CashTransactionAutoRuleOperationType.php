<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashTransactionAutoRuleOperationType: string
{
    case INFLOW = 'INFLOW';
    case OUTFLOW = 'OUTFLOW';
    case ANY = 'ANY';

    public function label(): string
    {
        return match ($this) {
            self::OUTFLOW => 'Отток',
            self::INFLOW => 'Приток',
            self::ANY => 'Любое',
        };
    }
}
