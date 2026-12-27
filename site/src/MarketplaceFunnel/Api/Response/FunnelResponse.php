<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Api\Response;

use App\MarketplaceFunnel\Application\DTO\FunnelReport;
use App\MarketplaceFunnel\Application\DTO\FunnelReportRow;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Воронка продаж для острова: страница строк, итог по всему отбору и справка о данных. */
#[OA\Schema(
    schema: 'FunnelResponse',
    required: ['days', 'unavailable_days', 'channels', 'sources', 'rows', 'total', 'total_rows', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'days', description: 'Кабинето-дней с данными за период', type: 'integer'),
        new OA\Property(property: 'unavailable_days', description: 'Кабинето-дней, которые маркетплейс не отдал по тарифу', type: 'integer'),
        new OA\Property(property: 'channels', description: 'Каналы компании с воронкой', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'sources', description: 'Источники переходов компании; search — часть total', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(ref: new Model(type: FunnelRowResponse::class))),
        new OA\Property(property: 'total', ref: new Model(type: FunnelStagesResponse::class)),
        new OA\Property(property: 'total_rows', description: 'Число товаров по фильтру', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class FunnelResponse
{
    /** @param list<FunnelReportRow> $pageRows строки текущей страницы */
    public function __construct(
        private FunnelReport $report,
        private array $pageRows,
        private int $page,
        private int $limit,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'days' => $this->report->days - $this->report->unavailableDays,
            'unavailable_days' => $this->report->unavailableDays,
            'channels' => $this->report->channels,
            'sources' => $this->report->sources,
            'rows' => array_map(static fn (FunnelReportRow $row): array => (new FunnelRowResponse($row))->toArray(), $this->pageRows),
            'total' => (new FunnelStagesResponse($this->report->total))->toArray(),
            'total_rows' => \count($this->report->rows),
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }
}
