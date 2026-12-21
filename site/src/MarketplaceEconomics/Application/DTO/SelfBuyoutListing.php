<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

/** Товар (листинг) для отметки самовыкупа: как его видит пользователь. */
final readonly class SelfBuyoutListing
{
    public function __construct(
        public string $id,
        /** SKU маркетплейса */
        public string $sku,
        public ?string $supplierSku,
        public ?string $title,
        /** ozon | wildberries */
        public string $channel,
        public ?string $size,
    ) {
    }
}
