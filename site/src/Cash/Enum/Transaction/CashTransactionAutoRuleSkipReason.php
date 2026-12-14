<?php

declare(strict_types=1);

namespace App\Cash\Enum\Transaction;

enum CashTransactionAutoRuleSkipReason: string
{
    case DELETED = 'SKIPPED_DELETED';
    case LOCKED_PERIOD = 'SKIPPED_LOCKED_PERIOD';
    case TRANSFER_LEG = 'SKIPPED_TRANSFER_LEG';
    case MANUAL_SPLIT = 'SKIPPED_MANUAL_SPLIT';

    public function label(): string
    {
        return match ($this) {
            self::DELETED => 'Удалённые операции нельзя изменять.',
            self::LOCKED_PERIOD => 'Операции закрытого периода нельзя изменять.',
            self::TRANSFER_LEG => 'Операция входит в перевод между счетами.',
            self::MANUAL_SPLIT => 'Операция разбита по статьям вручную — правило её не трогает.',
        };
    }
}
