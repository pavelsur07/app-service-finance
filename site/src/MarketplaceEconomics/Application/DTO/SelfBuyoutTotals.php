<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Самовыкупы периода, учтённые витриной: те же строки, что вычитают «Экономика SKU» и «Динамика». */
final readonly class SelfBuyoutTotals
{
    public function __construct(
        public int $quantity,
        public int $revenueMinor,
        public int $costPriceReturnMinor,
        /** Штук, у товара которых на дату не задана себестоимость: возвращать нечего. */
        public int $withoutCostPrice,
        /** Дни периода ещё пересчитываются (отметку изменили или удалили): суммы — по прежнему расчёту. */
        public bool $pending,
    ) {
    }
}
