<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanSkuOption;
use OpenApi\Attributes as OA;

/** Вариант фильтра «SKU» вкладки «РнП». */
#[OA\Schema(
    schema: 'SalesPlanSkuOptionResponse',
    required: ['value', 'channel', 'sku', 'supplier_sku', 'name'],
    properties: [
        new OA\Property(property: 'value', description: 'Значение параметра skus[]: канал:SKU', type: 'string', example: 'ozon:123'),
        new OA\Property(property: 'channel', type: 'string'),
        new OA\Property(property: 'sku', type: 'string'),
        new OA\Property(property: 'supplier_sku', type: 'string', nullable: true),
        new OA\Property(property: 'name', type: 'string', nullable: true),
    ],
)]
final readonly class SalesPlanSkuOptionResponse
{
    public function __construct(private SalesPlanSkuOption $option)
    {
    }

    /** @return array<string, ?string> */
    public function toArray(): array
    {
        return [
            'value' => $this->option->value,
            'channel' => $this->option->channel,
            'sku' => $this->option->sku,
            'supplier_sku' => $this->option->supplierSku,
            'name' => $this->option->name,
        ];
    }
}
