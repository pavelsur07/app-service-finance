<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashTransactionAutoRuleMode: string
{
    case DISABLED = 'disabled';
    case SUGGEST = 'suggest';
    case AUTOMATIC = 'automatic';

    public function label(): string
    {
        return match ($this) {
            self::DISABLED => 'Отключено',
            self::SUGGEST => 'Предлагать статью',
            self::AUTOMATIC => 'Применять автоматически',
        };
    }
}
