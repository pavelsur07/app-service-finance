<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Domain\PlanFactCell;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** План и факт одной клетки «РнП». Выполнение при нулевом плане и заказы Ozon без данных — `null`. */
#[OA\Schema(
    schema: 'SalesPlanFactCellResponse',
    required: ['plan', 'fact', 'qty_deviation', 'qty_completion', 'amount_deviation', 'amount_completion', 'gross_profit_deviation', 'ordered_qty', 'in_transit_qty', 'cancelled_qty'],
    properties: [
        new OA\Property(property: 'plan', ref: new Model(type: SalesPlanFiguresResponse::class)),
        new OA\Property(property: 'fact', ref: new Model(type: SalesPlanFiguresResponse::class)),
        new OA\Property(property: 'qty_deviation', description: 'Факт − план, шт', type: 'integer'),
        new OA\Property(property: 'qty_completion', description: 'Выполнение по шт, %', type: 'string', example: '75.0', nullable: true),
        new OA\Property(property: 'amount_deviation', description: 'Факт − план, ₽', type: 'string'),
        new OA\Property(property: 'amount_completion', description: 'Выполнение по ₽, %', type: 'string', example: '75.0', nullable: true),
        new OA\Property(property: 'gross_profit_deviation', description: 'Валовая прибыль: факт − план, ₽', type: 'string'),
        new OA\Property(property: 'ordered_qty', description: 'Ozon: заказано, шт', type: 'integer', nullable: true),
        new OA\Property(property: 'in_transit_qty', description: 'Ozon: в пути, шт', type: 'integer', nullable: true),
        new OA\Property(property: 'cancelled_qty', description: 'Ozon: отменено и возвращено до выкупа, шт', type: 'integer', nullable: true),
    ],
)]
final readonly class SalesPlanFactCellResponse
{
    public function __construct(private PlanFactCell $cell)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plan' => (new SalesPlanFiguresResponse($this->cell->plan))->toArray(),
            'fact' => (new SalesPlanFiguresResponse($this->cell->fact))->toArray(),
            'qty_deviation' => $this->cell->qtyDeviation(),
            'qty_completion' => $this->cell->qtyCompletion(),
            'amount_deviation' => SalesPlanFiguresResponse::rubles($this->cell->amountDeviation()),
            'amount_completion' => $this->cell->amountCompletion(),
            'gross_profit_deviation' => SalesPlanFiguresResponse::rubles($this->cell->grossProfitDeviation()),
            'ordered_qty' => $this->cell->orderedQty,
            'in_transit_qty' => $this->cell->inTransitQty,
            'cancelled_qty' => $this->cell->cancelledQty,
        ];
    }
}
