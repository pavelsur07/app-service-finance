<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Суммы к исключению из обычных продаж и прямых затрат в копейках, расход положительный. */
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
    ) {
    }
}
