<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Enum\Accounts\MoneyAccountType;

/** Счёт в отчёте «Остатки и счета»; суммы — decimal string в валюте счёта. */
final readonly class AccountBalanceRow
{
    public function __construct(
        public string $id,
        public string $name,
        public MoneyAccountType $type,
        public string $currency,
        public string $opening,
        public string $inflow,
        public string $outflow,
        public string $closing,
        public ?AccountBalanceGap $gap,
        public bool $closed,
        public string $minimum,
        public ?string $lastDigits,
        public ?string $lastOperation,
        public string $transferInflow,
        public string $transferOutflow,
        public bool $empty,
        public string $openingDate,
    ) {
    }
}
