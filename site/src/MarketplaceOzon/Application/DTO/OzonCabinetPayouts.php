<?php

declare(strict_types=1);

namespace App\MarketplaceOzon\Application\DTO;

/**
 * Расчёты кабинета с Ozon по балансу дня (`ozon.finance.balance`): долг Ozon на конец последнего дня, выплаты
 * и ожидаемая следующая выплата — прогноз по медианному интервалу прошлых выплат, не данные Ozon.
 */
final readonly class OzonCabinetPayouts
{
    /**
     * @param list<OzonPayout> $payouts новые первыми
     */
    public function __construct(
        public string $connectionRef,
        public \DateTimeImmutable $asOf,
        public int $debtMinor,
        public string $currency,
        public array $payouts,
        public ?\DateTimeImmutable $expectedPayout,
        public int $brokenDays,
    ) {
    }
}
