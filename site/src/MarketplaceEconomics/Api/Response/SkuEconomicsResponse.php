<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SkuEconomicsGroup;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsReport;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsRow;
use App\MarketplaceEconomics\Domain\SkuMetrics;
use App\Shared\Domain\ValueObject\Money;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Отчёт R1 «Экономика SKU» для острова: страница строк либо группы, итоги и справка о витрине. */
#[OA\Schema(
    schema: 'SkuEconomicsResponse',
    required: [
        'previous_from', 'previous_to', 'previous_total', 'stock_notes', 'kpi_change',
        'has_data', 'from', 'to', 'days', 'days_without_cost_price', 'channels', 'connections', 'connection_labels', 'group_by',
        'categorized_revenue_share', 'rows', 'groups', 'unallocated', 'total', 'total_rows', 'page', 'limit',
    ],
    properties: [
        new OA\Property(property: 'has_data', description: 'У компании есть кабинеты с витриной', type: 'boolean'),
        new OA\Property(property: 'from', type: 'string', format: 'date'),
        new OA\Property(property: 'to', type: 'string', format: 'date'),
        new OA\Property(property: 'previous_from', type: 'string', format: 'date'),
        new OA\Property(property: 'previous_to', type: 'string', format: 'date'),
        new OA\Property(property: 'previous_total', ref: new Model(type: SkuEconomicsMetricsResponse::class)),
        new OA\Property(property: 'kpi_change', description: 'Разница с прошлым периодом, ₽. Без операций за прошлый период — null', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string'), nullable: true),
        new OA\Property(property: 'stock_notes', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'days', description: 'Дней в витрине за период', type: 'integer'),
        new OA\Property(property: 'days_without_cost_price', description: 'Дней с продажами без себестоимости', type: 'integer'),
        new OA\Property(property: 'channels', description: 'Каналы с витриной', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'connections', description: 'Кабинеты с витриной', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(
            property: 'connection_labels',
            description: 'Подписи кабинетов: id → подпись. Порядок — по площадке, затем по подписи; без подключения — в конце',
            type: 'object',
            additionalProperties: new OA\AdditionalProperties(
                required: ['label', 'marketplace', 'named'],
                properties: [
                    new OA\Property(property: 'label', description: 'Название магазина, иначе «Ozon · Client-Id» или площадка; подключения нет — «Нет подключения · …»', type: 'string'),
                    new OA\Property(property: 'marketplace', description: 'Площадка; null — подключения у компании нет', type: 'string', nullable: true),
                    new OA\Property(property: 'named', description: 'Название магазина задано', type: 'boolean'),
                ],
                type: 'object',
            ),
        ),
        new OA\Property(property: 'group_by', description: 'Группировка строк; null — по SKU', type: 'string', enum: ['category', 'tag'], nullable: true),
        new OA\Property(property: 'categorized_revenue_share', description: 'Доля выручки строк с категорией, % — только по категориям', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'rows', description: 'Строки страницы; при группировке — пусто', type: 'array', items: new OA\Items(ref: new Model(type: SkuEconomicsRowResponse::class))),
        new OA\Property(property: 'groups', description: 'Группы целиком, без пагинации; по SKU — null', type: 'array', items: new OA\Items(ref: new Model(type: SkuEconomicsGroupResponse::class)), nullable: true),
        new OA\Property(property: 'unallocated', description: 'Затраты без товара; при отборе листингов — null', ref: new Model(type: SkuEconomicsMetricsResponse::class), nullable: true),
        new OA\Property(property: 'total', ref: new Model(type: SkuEconomicsMetricsResponse::class)),
        new OA\Property(property: 'total_rows', description: 'Число строк по фильтру; при группировке — 0', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class SkuEconomicsResponse
{
    /**
     * @param list<SkuEconomicsRow> $pageRows строки текущей страницы
     * @param array<string, array{label: string, marketplace: ?string, named: bool}> $connectionLabels подписи кабинетов
     */
    public function __construct(
        private SkuEconomicsReport $report,
        private array $pageRows,
        private int $totalRows,
        private int $page,
        private int $limit,
        private array $connectionLabels = [],
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $report = $this->report;

        return [
            'has_data' => $report->hasData(),
            'from' => $report->from->format('Y-m-d'),
            'to' => $report->to->format('Y-m-d'),
            'previous_from' => $report->previousFrom->format('Y-m-d'),
            'previous_to' => $report->previousTo->format('Y-m-d'),
            'previous_total' => (new SkuEconomicsMetricsResponse($report->previousTotal))->toArray(),
            'kpi_change' => $report->hasPrevious ? $this->kpiChange() : null,
            'stock_notes' => $report->stockNotes,
            'days' => $report->days,
            'days_without_cost_price' => $report->daysWithoutCostPrice,
            'channels' => $report->channels,
            'connections' => $report->connections,
            // объект и при пустом наборе: `[]` в JSON — список
            'connection_labels' => (object) $this->connectionLabels,
            'group_by' => $report->groupBy,
            'categorized_revenue_share' => $report->categorizedRevenueShare,
            'rows' => array_map(static fn (SkuEconomicsRow $row): array => (new SkuEconomicsRowResponse($row))->toArray(), $this->pageRows),
            'groups' => null === $report->groups ? null : array_map(static fn (SkuEconomicsGroup $group): array => (new SkuEconomicsGroupResponse($group))->toArray(), $report->groups),
            'unallocated' => null === $report->unallocated ? null : (new SkuEconomicsMetricsResponse($report->unallocated))->toArray(),
            'total' => (new SkuEconomicsMetricsResponse($report->total))->toArray(),
            'total_rows' => $this->totalRows,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }

    /** @return array<string, string> */
    private function kpiChange(): array
    {
        $values = static fn (SkuMetrics $m): array => [
            'revenue' => $m->revenue,
            'returns_amount' => $m->returnsAmount,
            'vat' => $m->vat,
            'cost_price' => $m->costPrice,
            'commission' => $m->commission,
            'logistics_to' => $m->logisticsTo,
            'logistics_back' => $m->logisticsBack,
            'ads' => $m->ads,
            'total_costs' => $m->totalCosts(),
            'md1' => $m->md1(),
            'md2' => $m->md2(),
            'full' => $m->full(),
        ];
        $previous = $values($this->report->previousTotal);
        $changes = [];
        foreach ($values($this->report->total) as $key => $current) {
            $changes[$key] = Money::fromMinor($current - $previous[$key], 'RUB')->toDecimalString();
        }

        return $changes;
    }
}
