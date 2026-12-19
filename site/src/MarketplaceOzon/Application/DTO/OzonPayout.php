<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\DTO;

/** Выплата Ozon продавцу за день (сумма — модуль `payments` дня, копейки). */
final readonly class OzonPayout
{
    public function __construct(
        public \DateTimeImmutable $date,
        public int $amountMinor,
    ) {
    }
}
