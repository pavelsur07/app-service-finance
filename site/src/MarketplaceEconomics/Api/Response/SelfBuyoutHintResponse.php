<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutListing;
use App\MarketplaceOperations\Application\DTO\CheapSale;
use App\Shared\Domain\ValueObject\Money;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutHintResponse',
    required: ['date', 'listing', 'price', 'usual_price', 'quantity'],
    properties: [
        new OA\Property(property: 'date', type: 'string', format: 'date'),
        new OA\Property(property: 'listing', ref: new Model(type: SelfBuyoutListingResponse::class)),
        new OA\Property(property: 'price', description: 'Цена продавца за штуку, ₽', type: 'string'),
        new OA\Property(property: 'usual_price', description: 'Обычная цена товара (медиана), ₽', type: 'string'),
        new OA\Property(property: 'quantity', description: 'Продано штук по этой цене', type: 'integer'),
    ],
)]
final readonly class SelfBuyoutHintResponse
{
    public function __construct(private CheapSale $sale, private SelfBuyoutListing $listing)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'date' => $this->sale->date,
            'listing' => (new SelfBuyoutListingResponse($this->listing))->toArray(),
            'price' => Money::fromMinor($this->sale->priceMinor, 'RUB')->toDecimalString(),
            'usual_price' => Money::fromMinor($this->sale->usualPriceMinor, 'RUB')->toDecimalString(),
            'quantity' => $this->sale->quantity,
        ];
    }
}
