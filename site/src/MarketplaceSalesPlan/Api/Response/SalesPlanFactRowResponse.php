<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Строка «РнП»: период «Динамики» (`from`–`to`) или товар вида «Товары» (без листинга — `without_listing`). */
#[OA\Schema(
    schema: 'SalesPlanFactRowResponse',
    required: ['label', 'from', 'to', 'listing_id', 'channel', 'sku', 'supplier_sku', 'size', 'cell', 'maturing', 'out_of_plan', 'without_listing', 'without_cost', 'fact_incomplete'],
    properties: [
        new OA\Property(property: 'label', description: 'Подпись периода или название товара', type: 'string'),
        new OA\Property(property: 'from', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'to', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'listing_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'channel', type: 'string', nullable: true),
        new OA\Property(property: 'sku', type: 'string', nullable: true),
        new OA\Property(property: 'supplier_sku', type: 'string', nullable: true),
        new OA\Property(property: 'size', type: 'string', nullable: true),
        new OA\Property(property: 'cell', ref: new Model(type: SalesPlanFactCellResponse::class)),
        new OA\Property(property: 'maturing', description: 'Заказы периода ещё выкупают', type: 'boolean'),
        new OA\Property(property: 'out_of_plan', description: 'Продажи товара, которого нет в плане', type: 'boolean'),
        new OA\Property(property: 'without_listing', description: 'Продажи, не найденные среди листингов', type: 'boolean'),
        new OA\Property(property: 'without_cost', description: 'Часть продаж без себестоимости: валовая прибыль завышена', type: 'boolean'),
        new OA\Property(property: 'fact_incomplete', description: 'Часть периода без факта маркетплейса', type: 'boolean'),
    ],
)]
final readonly class SalesPlanFactRowResponse
{
    public function __construct(private SalesPlanFactRow $row)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'label' => $this->row->label,
            'from' => $this->row->from,
            'to' => $this->row->to,
            'listing_id' => $this->row->listingId,
            'channel' => $this->row->channel,
            'sku' => $this->row->sku,
            'supplier_sku' => $this->row->supplierSku,
            'size' => $this->row->size,
            'cell' => (new SalesPlanFactCellResponse($this->row->cell))->toArray(),
            'maturing' => $this->row->maturing,
            'out_of_plan' => $this->row->outOfPlan,
            'without_listing' => $this->row->withoutListing,
            'without_cost' => $this->row->withoutCost,
            'fact_incomplete' => $this->row->beforeFact,
        ];
    }
}
