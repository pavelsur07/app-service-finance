<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactReport;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** «РнП» для острова: «Динамика» — все периоды сразу, «Товары» — страница строк; итоги — по всему отбору. */
#[OA\Schema(
    schema: 'SalesPlanFactResponse',
    required: ['from', 'to', 'step', 'view', 'rows', 'total', 'to_date', 'maturing_days', 'fact_since', 'gap_days', 'without_cost', 'total_rows', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'from', type: 'string', format: 'date'),
        new OA\Property(property: 'to', type: 'string', format: 'date'),
        new OA\Property(property: 'step', type: 'string', enum: ['day', 'week', 'month']),
        new OA\Property(property: 'view', type: 'string', enum: ['dynamics', 'listings']),
        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(ref: new Model(type: SalesPlanFactRowResponse::class))),
        new OA\Property(property: 'total', ref: new Model(type: SalesPlanFactCellResponse::class)),
        new OA\Property(property: 'to_date', ref: new Model(type: SalesPlanFactCellResponse::class), description: 'По вчера включительно'),
        new OA\Property(property: 'maturing_days', type: 'integer'),
        new OA\Property(property: 'fact_since', description: 'Первый день факта маркетплейсов фильтра; null — факта нет', type: 'array', items: new OA\Items(required: ['channel', 'since'], properties: [
            new OA\Property(property: 'channel', type: 'string'),
            new OA\Property(property: 'since', type: 'string', format: 'date', nullable: true),
        ], type: 'object')),
        new OA\Property(property: 'gap_days', description: 'Дней периода с ещё не обработанным фактом', type: 'integer'),
        new OA\Property(property: 'without_cost', type: 'boolean'),
        new OA\Property(property: 'total_rows', description: 'Строк по фильтру', type: 'integer'),
        new OA\Property(property: 'page', description: 'У «Динамики» всегда 1', type: 'integer'),
        new OA\Property(property: 'limit', description: 'Строк на странице «Товаров»', type: 'integer'),
    ],
)]
final readonly class SalesPlanFactResponse
{
    /** @param list<SalesPlanFactRow> $rows строки текущей страницы */
    public function __construct(
        private SalesPlanFactReport $report,
        private SalesPlanFactFilter $filter,
        private array $rows,
        private int $page,
        private int $limit,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $factSince = [];
        foreach ($this->report->factSince as $channel => $since) {
            $factSince[] = ['channel' => $channel, 'since' => $since];
        }

        return [
            'from' => $this->filter->from->format('Y-m-d'),
            'to' => $this->filter->to->format('Y-m-d'),
            'step' => $this->filter->step,
            'view' => $this->filter->view,
            'rows' => array_map(static fn (SalesPlanFactRow $row): array => (new SalesPlanFactRowResponse($row))->toArray(), $this->rows),
            'total' => (new SalesPlanFactCellResponse($this->report->total))->toArray(),
            'to_date' => (new SalesPlanFactCellResponse($this->report->toDate))->toArray(),
            'maturing_days' => $this->report->maturingDays,
            'fact_since' => $factSince,
            'gap_days' => $this->report->gapDays,
            'without_cost' => $this->report->withoutCost,
            'total_rows' => \count($this->report->rows),
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}
