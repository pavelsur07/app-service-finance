<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutTotals;
use App\Shared\Domain\ValueObject\Money;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutTotalsResponse',
    required: ['quantity', 'revenue', 'cost_price_return', 'without_cost_price', 'pending'],
    properties: [
        new OA\Property(property: 'quantity', description: 'Учтено штук за весь период', type: 'integer'),
        new OA\Property(property: 'revenue', description: 'Выручка, убранная из продаж, ₽', type: 'string'),
        new OA\Property(property: 'cost_price_return', description: 'Возврат себестоимости, ₽ — как в «Экономике SKU» за тот же период', type: 'string'),
        new OA\Property(property: 'without_cost_price', description: 'Штук без заданной себестоимости', type: 'integer'),
        new OA\Property(property: 'pending', description: 'Дни периода пересчитываются: итог — по прежнему расчёту', type: 'boolean'),
    ],
)]
final readonly class SelfBuyoutTotalsResponse
{
    public function __construct(private SelfBuyoutTotals $totals)
    {
    }

    /** @return array<string, bool|int|string> */
    public function toArray(): array
    {
        return [
            'quantity' => $this->totals->quantity,
            'revenue' => Money::fromMinor($this->totals->revenueMinor, 'RUB')->toDecimalString(),
            'cost_price_return' => Money::fromMinor($this->totals->costPriceReturnMinor, 'RUB')->toDecimalString(),
            'without_cost_price' => $this->totals->withoutCostPrice,
            'pending' => $this->totals->pending,
        ];
    }
}
