<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Листинг и его план за месяц. */
#[OA\Schema(
    schema: 'SalesPlanRowResponse',
    required: ['listing_id', 'channel', 'sku', 'supplier_sku', 'size', 'name', 'is_active', 'plan', 'days'],
    properties: [
        new OA\Property(property: 'listing_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'channel', type: 'string'),
        new OA\Property(property: 'sku', type: 'string'),
        new OA\Property(property: 'supplier_sku', type: 'string', nullable: true),
        new OA\Property(property: 'size', type: 'string', nullable: true),
        new OA\Property(property: 'name', type: 'string', nullable: true),
        new OA\Property(property: 'is_active', description: 'false — листинг в архиве', type: 'boolean'),
        new OA\Property(property: 'plan', ref: new Model(type: SalesPlanFiguresResponse::class)),
        new OA\Property(property: 'days', description: 'Дней с планом', type: 'integer'),
    ],
)]
final readonly class SalesPlanRowResponse
{
    public function __construct(private SalesPlanPageRow $row)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'listing_id' => $this->row->listingId,
            'channel' => $this->row->channel,
            'sku' => $this->row->sku,
            'supplier_sku' => $this->row->supplierSku,
            'size' => $this->row->size,
            'name' => $this->row->name,
            'is_active' => $this->row->isActive,
            'plan' => (new SalesPlanFiguresResponse($this->row->plan))->toArray(),
            'days' => $this->row->days,
        ];
    }
}
