<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Api\Response;

use App\MarketplaceFunnel\Application\DTO\FunnelReportRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'FunnelRowResponse',
    required: ['channel', 'sku', 'title', 'supplier_sku', 'stages', 'conversions'],
    properties: [
        new OA\Property(property: 'channel', type: 'string', example: 'ozon'),
        new OA\Property(property: 'sku', description: 'SKU Ozon или nmId WB', type: 'string'),
        new OA\Property(property: 'title', description: 'Название листинга; листинга нет — null', type: 'string', nullable: true),
        new OA\Property(property: 'supplier_sku', description: 'Артикул продавца', type: 'string', nullable: true),
        new OA\Property(property: 'stages', ref: new Model(type: FunnelStagesResponse::class)),
        new OA\Property(
            property: 'conversions',
            description: 'Конверсия из предыдущей ступени, %; null — одной из ступеней нет либо база нулевая',
            required: ['card_views', 'cart_adds', 'orders', 'buyouts', 'cancels'],
            properties: [
                new OA\Property(property: 'card_views', type: 'number', format: 'float', nullable: true),
                new OA\Property(property: 'cart_adds', type: 'number', format: 'float', nullable: true),
                new OA\Property(property: 'orders', type: 'number', format: 'float', nullable: true),
                new OA\Property(property: 'buyouts', type: 'number', format: 'float', nullable: true),
                new OA\Property(property: 'cancels', type: 'number', format: 'float', nullable: true),
            ],
            type: 'object',
        ),
    ],
)]
final readonly class FunnelRowResponse
{
    public function __construct(private FunnelReportRow $row)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'channel' => $this->row->channel,
            'sku' => $this->row->sku,
            'title' => $this->row->title,
            'supplier_sku' => $this->row->supplierSku,
            'stages' => (new FunnelStagesResponse($this->row))->toArray(),
            'conversions' => [
                'card_views' => $this->row->conversion('impressions', 'card_views'),
                'cart_adds' => $this->row->conversion('card_views', 'cart_adds'),
                'orders' => $this->row->conversion('cart_adds', 'orders'),
                'buyouts' => $this->row->conversion('orders', 'buyouts'),
                'cancels' => $this->row->conversion('orders', 'cancels'),
            ],
        ];
    }
}
