<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Суммы в копейках. НДС и затраты МП справочные. Расход самовыкупа равен вознаграждению и потере товара. */
final readonly class DirectSelfBuyout
{
    public function __construct(
        public int $quantity,
        public int $revenue,
        public int $buyerPrice,
        public int $vat,
        public int $costPrice,
        public int $commission,
        public int $logistics,
        public int $acquiring,
        public int $fee,
        public int $loss,
        public int $expense,
        public int $lastMile = 0,
        /** Суммы — по цене самих продаж, а не средняя дня. */
        public bool $priced = false,
        /** Из них выкуплено ради возврата товара: штуки и часть `expense` — не продвижение. */
        public int $goodsReturnQuantity = 0,
        public int $goodsReturnExpense = 0,
    ) {
    }
}
