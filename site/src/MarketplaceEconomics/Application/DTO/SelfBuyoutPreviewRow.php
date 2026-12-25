<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Строка предпросмотра импорта: разобранные значения и найденный товар либо текст ошибки. */
final readonly class SelfBuyoutPreviewRow
{
    public function __construct(
        public int $rowNumber,
        public string $article,
        /** Y-m-d */
        public ?string $date,
        public ?SelfBuyoutListing $listing,
        public ?int $quantity,
        public ?int $agentFeeMinor,
        public bool $goodsReturned,
        public ?string $error,
        /** Цена продавца за штуку; null — не указана. */
        public ?int $salePriceMinor = null,
    ) {
    }
}
