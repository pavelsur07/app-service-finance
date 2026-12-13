<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SkuEconomicsRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SkuEconomicsRowResponse',
    required: ['listing_id', 'sku', 'title', 'supplier_sku', 'channel', 'category', 'tags', 'abc_revenue', 'abc_profit', 'metrics'],
    properties: [
        new OA\Property(property: 'listing_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'sku', type: 'string'),
        new OA\Property(property: 'title', type: 'string', nullable: true),
        new OA\Property(property: 'supplier_sku', description: 'Артикул продавца', type: 'string', nullable: true),
        new OA\Property(property: 'channel', description: 'Канал листинга; листинг не найден — null', type: 'string', nullable: true, example: 'ozon'),
        new OA\Property(property: 'category', description: 'Название категории листинга', type: 'string', nullable: true),
        new OA\Property(property: 'tags', description: 'Названия тегов листинга', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'abc_revenue', description: 'ABC по обороту', type: 'string', enum: ['A', 'B', 'C', 'D']),
        new OA\Property(property: 'abc_profit', description: 'ABC по СМ3; без разнесения — null', type: 'string', enum: ['A', 'B', 'C', 'D'], nullable: true),
        new OA\Property(property: 'metrics', ref: new Model(type: SkuEconomicsMetricsResponse::class)),
    ],
)]
final readonly class SkuEconomicsRowResponse
{
    public function __construct(private SkuEconomicsRow $row)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'listing_id' => $this->row->listingId,
            'sku' => $this->row->sku,
            'title' => $this->row->title,
            'supplier_sku' => $this->row->supplierSku,
            'channel' => $this->row->channel,
            'category' => $this->row->category,
            'tags' => $this->row->tags,
            'abc_revenue' => $this->row->abcRevenue->value,
            'abc_profit' => $this->row->abcProfit?->value,
            'metrics' => (new SkuEconomicsMetricsResponse($this->row->current))->toArray(),
        ];
    }
}
