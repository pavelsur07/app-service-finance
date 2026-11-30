<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

use App\MarketplaceSalesPlan\Domain\PlanFactCell;

/**
 * Отчёт «РнП»: строки вида, итог (= сумма строк), план и факт по вчера включительно, число дозревающих
 * дней периода, первый день факта по каналам фильтра (`null` — факта канала нет) и признак, что часть
 * проданного — без себестоимости (валовая прибыль факта завышена), число дней периода с ещё не переведённым фактом.
 */
final readonly class SalesPlanFactReport
{
    /**
     * @param list<SalesPlanFactRow> $rows
     * @param array<string, string|null> $factSince канал → Y-m-d
     */
    public function __construct(
        public array $rows,
        public PlanFactCell $total,
        public PlanFactCell $toDate,
        public int $maturingDays,
        public array $factSince,
        public bool $withoutCost = false,
        public int $gapDays = 0,
    ) {
    }
}
