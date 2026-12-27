<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use App\MarketplaceSalesPlan\Domain\SalesFigures;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Вкладка «План» для острова: страница листингов и итог по всему отбору. */
#[OA\Schema(
    schema: 'SalesPlanResponse',
    required: ['month', 'month_label', 'rows', 'total', 'total_rows', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'month', type: 'string', example: '2026-12'),
        new OA\Property(property: 'month_label', type: 'string', example: 'декабрь 2026'),
        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(ref: new Model(type: SalesPlanRowResponse::class))),
        new OA\Property(property: 'total', ref: new Model(type: SalesPlanFiguresResponse::class)),
        new OA\Property(property: 'total_rows', description: 'Листингов по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class SalesPlanResponse
{
    /**
     * @param list<SalesPlanPageRow> $rows весь отбор
     * @param list<SalesPlanPageRow> $pageRows строки текущей страницы
     */
    public function __construct(
        private SalesPlanPageFilter $filter,
        private array $rows,
        private array $pageRows,
        private int $page,
        private int $limit,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $total = array_reduce($this->rows, static fn (SalesFigures $sum, SalesPlanPageRow $row): SalesFigures => $sum->add($row->plan), new SalesFigures());

        return [
            'month' => $this->filter->month,
            'month_label' => $this->filter->monthLabel(),
            'rows' => array_map(static fn (SalesPlanPageRow $row): array => (new SalesPlanRowResponse($row))->toArray(), $this->pageRows),
            'total' => (new SalesPlanFiguresResponse($total))->toArray(),
            'total_rows' => \count($this->rows),
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}
