<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Продажи товара за день по одной цене продавца; суммы — за штуку, копейки. */
final readonly class SelfBuyoutSale
{
    public function __construct(
        public int $priceMinor,
        /** Заплатил покупатель: цена продавца без СПП и соинвестирования. */
        public int $buyerPriceMinor,
        public int $quantity,
    ) {
    }
}
