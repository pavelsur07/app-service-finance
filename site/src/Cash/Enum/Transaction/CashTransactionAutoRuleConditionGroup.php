<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashTransactionAutoRuleConditionGroup: string
{
    case REQUIRED = 'REQUIRED';
    case ALTERNATIVE = 'ALTERNATIVE';
    case EXCLUSION = 'EXCLUSION';

    public function label(): string
    {
        return match ($this) {
            self::REQUIRED => 'Обязательное',
            self::ALTERNATIVE => 'Альтернатива',
            self::EXCLUSION => 'Исключение',
        };
    }
}
