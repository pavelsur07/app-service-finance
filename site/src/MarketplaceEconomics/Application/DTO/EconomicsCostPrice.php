<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/**
 * Себестоимость за период по витрине, цена листинга на день операции. `amountMinor` — нетто: продано
 * за вычетом возвращённого, со знаком затраты (обычно ≤ 0); `returnsMinor` — себестоимость
 * возвращённого (≥ 0), уже учтённая в нетто: себестоимость проданного = `amountMinor − returnsMinor`.
 * `daysWithout` — дней кабинетов, где у части проданного или возвращённого нет цены.
 */
final readonly class EconomicsCostPrice
{
    public function __construct(
        public int $amountMinor,
        public int $daysWithout,
        public int $returnsMinor = 0,
    ) {
    }
}
