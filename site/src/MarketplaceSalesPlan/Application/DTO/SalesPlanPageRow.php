<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\DTO;

use App\MarketplaceSalesPlan\Domain\SalesFigures;

/**
 * Строка вкладки «План»: листинг и его план за месяц. `days` — дней с планом.
 */
final readonly class SalesPlanPageRow
{
    public function __construct(
        public string $listingId,
        public string $channel,
        public string $sku,
        public ?string $supplierSku,
        public ?string $size,
        public ?string $name,
        public bool $isActive,
        public SalesFigures $plan,
        public int $days,
    ) {
    }
}
