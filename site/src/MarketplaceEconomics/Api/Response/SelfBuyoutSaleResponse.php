<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutSale;
use App\Shared\Domain\ValueObject\Money;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutSaleResponse',
    required: ['price', 'buyer_price', 'quantity'],
    properties: [
        new OA\Property(property: 'price', description: 'Цена продавца за штуку, ₽', type: 'string'),
        new OA\Property(property: 'buyer_price', description: 'Заплатил покупатель за штуку, ₽', type: 'string'),
        new OA\Property(property: 'quantity', description: 'Продано штук по этой цене', type: 'integer'),
    ],
)]
final readonly class SelfBuyoutSaleResponse
{
    public function __construct(private SelfBuyoutSale $sale)
    {
    }

    /** @return array{price: string, buyer_price: string, quantity: int} */
    public function toArray(): array
    {
        return [
            'price' => Money::fromMinor($this->sale->priceMinor, 'RUB')->toDecimalString(),
            'buyer_price' => Money::fromMinor($this->sale->buyerPriceMinor, 'RUB')->toDecimalString(),
            'quantity' => $this->sale->quantity,
        ];
    }
}
