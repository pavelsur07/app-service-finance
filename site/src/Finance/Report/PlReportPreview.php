<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Finance\Enum\PLValueFormat;

/** Построенный отчёт ОПиУ: колонки — периоды либо проекты с «Итого». */
final readonly class PlReportPreview
{
    /**
     * @param list<PlReportPeriod>|null $periods null — отчёт по проектам
     * @param list<array{id: string, name: string, isOverhead: bool}> $projects
     * @param list<array{id: string, code: ?string, name: string, level: int, type: string, values: array<string, string>}> $rows
     * @param array<string, array<string, float>> $rawValues
     * @param array<string, PLValueFormat> $formats
     * @param list<string> $warnings
     */
    public function __construct(
        public ?array $periods,
        public array $projects,
        public array $rows,
        public array $rawValues,
        public array $formats,
        public array $warnings,
    ) {
    }

    /** @return list<array{id: string, label: string, is_shared: bool}> */
    public function columns(): array
    {
        if (null !== $this->periods) {
            return array_map(
                static fn (PlReportPeriod $period): array => ['id' => $period->id, 'label' => $period->label, 'is_shared' => false],
                $this->periods,
            );
        }

        return [
            ...array_map(
                static fn (array $project): array => ['id' => $project['id'], 'label' => $project['name'], 'is_shared' => $project['isOverhead']],
                $this->projects,
            ),
            ['id' => '_total', 'label' => 'Итого', 'is_shared' => false],
        ];
    }
}
