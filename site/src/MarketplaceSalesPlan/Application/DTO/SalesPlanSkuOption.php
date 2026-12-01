<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

/**
 * Вариант фильтра «SKU» вкладки «РнП»: SKU маркетплейса со всеми его размерами; `value` — `канал:SKU`.
 */
final readonly class SalesPlanSkuOption
{
    public function __construct(
        public string $value,
        public string $channel,
        public string $sku,
        public ?string $supplierSku = null,
        public ?string $name = null,
    ) {
    }
}
