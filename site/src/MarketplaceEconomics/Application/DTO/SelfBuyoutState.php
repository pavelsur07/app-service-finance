<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\DTO;

use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;

/** Значение отметки самовыкупа в базе — для журнала изменений. */
final readonly class SelfBuyoutState
{
    public function __construct(
        public string $id,
        public string $listingId,
        /** Y-m-d */
        public string $date,
        public int $quantity,
        public int $agentFeeMinor,
        public bool $goodsReturned,
        public ?int $salePriceMinor = null,
        public SelfBuyoutPurpose $purpose = SelfBuyoutPurpose::PROMOTION,
    ) {
    }
}
