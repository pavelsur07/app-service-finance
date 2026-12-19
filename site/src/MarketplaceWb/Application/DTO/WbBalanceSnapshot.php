<?php

declare(strict_types=1);

namespace App\MarketplaceWb\Application\DTO;

/**
 * Снимок баланса продавца WB за день (`wb.finance.balance`): `current` — баланс (минус — долг продавца),
 * `forWithdraw` — доступно к выводу; копейки, момент запроса к WB.
 */
final readonly class WbBalanceSnapshot
{
    public function __construct(
        public \DateTimeImmutable $date,
        public \DateTimeImmutable $fetchedAt,
        public int $currentMinor,
        public ?int $forWithdrawMinor,
        public string $currency,
    ) {
    }
}
