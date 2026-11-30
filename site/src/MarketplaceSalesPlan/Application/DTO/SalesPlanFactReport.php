<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

use App\MarketplaceSalesPlan\Domain\PlanFactCell;

/**
 * Отчёт «РнП»: строки вида, итог (= сумма строк), план и факт по вчера включительно, число дозревающих
 * дней периода и первый день факта по каналам фильтра (`null` — факта канала нет).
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
    ) {
    }
}
