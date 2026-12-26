<?php

declare(strict_types=1);

namespace App\MarketplaceOperations\Application\DTO;

/** Продажи товара за день по цене заметно ниже его обычной. */
final readonly class CheapSale
{
    public function __construct(
        public string $listingId,
        public string $date,
        /** Цена продавца за штуку, копейки. */
        public int $priceMinor,
        /** Обычная цена — медиана продаж товара, копейки. */
        public int $usualPriceMinor,
        public int $quantity,
    ) {
    }
}
