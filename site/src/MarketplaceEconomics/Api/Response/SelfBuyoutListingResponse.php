<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutListing;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutListingResponse',
    required: ['id', 'sku', 'supplier_sku', 'title', 'channel', 'size'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'sku', description: 'SKU маркетплейса', type: 'string'),
        new OA\Property(property: 'supplier_sku', description: 'Артикул продавца', type: 'string', nullable: true),
        new OA\Property(property: 'title', type: 'string', nullable: true),
        new OA\Property(property: 'channel', type: 'string', example: 'ozon'),
        new OA\Property(property: 'size', type: 'string', nullable: true),
    ],
)]
final readonly class SelfBuyoutListingResponse
{
    public function __construct(private SelfBuyoutListing $listing)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->listing->id,
            'sku' => $this->listing->sku,
            'supplier_sku' => $this->listing->supplierSku,
            'title' => $this->listing->title,
            'channel' => $this->listing->channel,
            'size' => $this->listing->size,
        ];
    }
}
