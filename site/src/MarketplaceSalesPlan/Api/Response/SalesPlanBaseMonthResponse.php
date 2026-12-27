<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanBaseSuggestion;
use OpenApi\Attributes as OA;

/** Факт месяца-основы для подстановки в панель «План»; `qty` 0 — подставлять нечего. */
#[OA\Schema(
    schema: 'SalesPlanBaseMonthResponse',
    required: ['month', 'label', 'qty', 'check', 'unit_cost', 'maturing', 'incomplete'],
    properties: [
        new OA\Property(property: 'month', type: 'string', example: '2026-11'),
        new OA\Property(property: 'label', type: 'string', example: 'ноябрь 2026'),
        new OA\Property(property: 'qty', type: 'integer'),
        new OA\Property(property: 'check', description: 'Средний чек до СПП, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'unit_cost', description: 'Цена листинга на 1-е число месяца плана, ₽; null — цены нет', type: 'string', nullable: true),
        new OA\Property(property: 'maturing', description: 'Месяц ещё дозревает: факт занижен', type: 'boolean'),
        new OA\Property(property: 'incomplete', description: 'Часть дней без факта маркетплейса', type: 'boolean'),
    ],
)]
final readonly class SalesPlanBaseMonthResponse
{
    public function __construct(private SalesPlanBaseSuggestion $base)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'month' => $this->base->month,
            'label' => $this->base->label,
            'qty' => $this->base->qty,
            'check' => null === $this->base->checkMinor ? null : SalesPlanFiguresResponse::rubles($this->base->checkMinor),
            'unit_cost' => null === $this->base->unitCostMinor ? null : SalesPlanFiguresResponse::rubles($this->base->unitCostMinor),
            'maturing' => $this->base->maturing,
            'incomplete' => $this->base->incomplete,
        ];
    }
}
