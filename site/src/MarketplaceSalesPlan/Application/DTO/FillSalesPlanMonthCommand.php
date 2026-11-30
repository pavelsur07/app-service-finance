<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Заполнить месяц плана выбранных листингов одинаковыми значениями: продажи за месяц раскладываются
 * по дням, чек и себестоимость — за единицу в копейках. Себестоимость `null` — цена листинга на
 * первый день месяца (без цены — 0).
 */
final readonly class FillSalesPlanMonthCommand
{
    /**
     * @param list<string> $listingIds
     */
    public function __construct(
        public string $companyId,
        public array $listingIds,
        public string $month,
        public int $salesQty,
        public int $checkMinor,
        public ?int $unitCostMinor,
    ) {
    }
}
