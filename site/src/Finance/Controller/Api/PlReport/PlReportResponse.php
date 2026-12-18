<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PlReport;

use App\Finance\Enum\PLValueFormat;
use App\Finance\Report\PlReportPreview;
use App\Finance\Report\PlReportPreviewParams;
use OpenApi\Attributes as OA;

/** Отчёт ОПиУ для острова: применённые фильтры, колонки и строки дерева в порядке обхода. */
#[OA\Schema(
    schema: 'PlReportResponse',
    required: ['filters', 'projects', 'centers', 'columns', 'rows', 'warnings', 'journal_hint'],
    properties: [
        new OA\Property(property: 'filters', required: ['from', 'to', 'grouping', 'layout', 'show_meta', 'project_ids', 'center_ids'], properties: [
            new OA\Property(property: 'from', type: 'string', format: 'date'),
            new OA\Property(property: 'to', type: 'string', format: 'date'),
            new OA\Property(property: 'grouping', type: 'string', enum: ['day', 'week', 'month', 'quarter']),
            new OA\Property(property: 'layout', type: 'string', enum: ['periods', 'projects']),
            new OA\Property(property: 'show_meta', type: 'boolean'),
            new OA\Property(property: 'project_ids', description: 'null — все проекты', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
            new OA\Property(property: 'center_ids', description: 'null — все ЦФО', type: 'array', items: new OA\Items(type: 'string'), nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'projects', description: 'Проекты для фильтра', type: 'array', items: new OA\Items(required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'centers', description: 'Активные ЦФО для фильтра', type: 'array', items: new OA\Items(required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'columns', description: 'Периоды либо проекты и «Итого» (`_total`)', type: 'array', items: new OA\Items(required: ['id', 'label', 'is_shared', 'journal', 'journal_skip'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'is_shared', description: 'Проект общих расходов', type: 'boolean'),
            new OA\Property(property: 'journal', description: 'Фильтры журнала операций ОПиУ для ячеек колонки; null — перехода нет', type: 'object', nullable: true, additionalProperties: new OA\AdditionalProperties(type: 'string')),
            new OA\Property(property: 'journal_skip', description: 'Строки без перехода в этой колонке: журнал показал бы операции, которых в отчёте нет', type: 'array', items: new OA\Items(type: 'string')),
        ], type: 'object')),
        new OA\Property(property: 'rows', type: 'array', items: new OA\Items(required: ['id', 'code', 'name', 'level', 'type', 'format', 'values', 'drill'], properties: [
            new OA\Property(property: 'id', type: 'string'),
            new OA\Property(property: 'code', type: 'string', nullable: true),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'level', description: 'Глубина в дереве, корень — 1', type: 'integer'),
            new OA\Property(property: 'type', type: 'string'),
            new OA\Property(property: 'format', type: 'string', enum: ['MONEY', 'PERCENT', 'RATIO', 'QTY']),
            new OA\Property(property: 'values', description: 'id колонки → значение ValueFormatter', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
            new OA\Property(property: 'drill', description: 'Значение — сумма операций статьи (с вложенными): ячейка ведёт в журнал', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'warnings', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'journal_hint', description: 'Почему из ячеек нельзя перейти в журнал', type: 'string', nullable: true),
    ],
)]
final readonly class PlReportResponse
{
    /**
     * @param array{
     *   rows: list<string>,
     *   columns: array<string, array{filter: array<string, string>, skip: list<string>}|null>,
     *   hint: string|null,
     * } $journal переход в журнал операций (`PlReportDrilldown::build()`)
     */
    public function __construct(
        private PlReportPreviewParams $params,
        private PlReportPreview $report,
        private array $journal,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'filters' => $this->params->filters(),
            ...$this->params->references(),
            'columns' => array_map(
                fn (array $column): array => $column + [
                    'journal' => $this->journal['columns'][$column['id']]['filter'] ?? null,
                    'journal_skip' => $this->journal['columns'][$column['id']]['skip'] ?? [],
                ],
                $this->report->columns(),
            ),
            'rows' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'level' => $row['level'],
                'type' => $row['type'],
                'format' => ($this->report->formats[$row['id']] ?? PLValueFormat::MONEY)->value,
                'values' => (object) $row['values'],
                'drill' => \in_array($row['id'], $this->journal['rows'], true),
            ], $this->report->rows),
            'warnings' => $this->report->warnings,
            'journal_hint' => $this->journal['hint'],
        ];
    }
}
