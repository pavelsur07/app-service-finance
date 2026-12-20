<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Accounts\AccountBalanceGapReason;

/**
 * Разница «на конец» − («на начало» + поступления − расход) и её причина. Для `MISMATCH` — без части,
 * объяснённой начальным остатком внутри периода и операциями до него.
 */
final readonly class AccountBalanceGap
{
    /** @param \DateTimeImmutable|null $openingDate дата начального остатка, если причина в ней */
    public function __construct(
        public AccountBalanceGapReason $reason,
        public string $amount,
        public ?\DateTimeImmutable $openingDate = null,
    ) {
    }
}
