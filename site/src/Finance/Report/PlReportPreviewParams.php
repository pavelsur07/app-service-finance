<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Company\Application\DTO\FinancialResponsibilityCenterDTO;
use App\Company\Entity\ProjectDirection;

/** Разобранные параметры отчёта ОПиУ: одни и те же у страницы, API острова, JSON и XLSX. */
final readonly class PlReportPreviewParams
{
    /**
     * @param 'day'|'week'|'month'|'quarter' $grouping
     * @param 'periods'|'projects' $layout
     * @param bool $plural отбор задан списками или `projectFiltersPresent=all`, а не прежними одиночными параметрами
     * @param list<ProjectDirection> $projects проекты компании в порядке справочника
     * @param list<FinancialResponsibilityCenterDTO> $responsibilityCenters
     * @param list<string>|null $selectedProjectIds null — без ограничения
     * @param list<string>|null $selectedResponsibilityCenterIds null — без ограничения
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public string $grouping,
        public string $layout,
        public bool $showMeta,
        public bool $plural,
        public array $projects,
        public array $responsibilityCenters,
        public ?array $selectedProjectIds,
        public ?array $selectedResponsibilityCenterIds,
        public ?string $legacyProjectId,
        public ?string $legacyResponsibilityCenterId,
    ) {
    }

    /** @return list<ProjectDirection>|null null — все проекты (операции без проекта регистр ОПиУ не пишет) */
    public function projectFilter(): ?array
    {
        $ids = $this->selectedProjectIds;

        return null === $ids ? null : array_values(array_filter(
            $this->projects,
            static fn (ProjectDirection $project): bool => \in_array((string) $project->getId(), $ids, true),
        ));
    }

    /**
     * Колонки «По проектам»: прежний одиночный `projectDirectionId` их никогда не сужал.
     *
     * @return list<ProjectDirection>
     */
    public function comparedProjects(): array
    {
        return $this->plural ? ($this->projectFilter() ?? $this->projects) : $this->projects;
    }

    /** Проект общих расходов — по названию «Общий…». */
    public function overheadProject(): ?ProjectDirection
    {
        foreach ($this->projects as $project) {
            if (str_starts_with(mb_strtolower(trim($project->getName())), 'общий')) {
                return $project;
            }
        }

        return null;
    }

    /**
     * Справочники панели фильтров.
     *
     * @return array{projects: list<array{id: string, name: string}>, centers: list<array{id: string, name: string}>}
     */
    public function references(): array
    {
        return [
            'projects' => array_map(
                static fn (ProjectDirection $project): array => ['id' => (string) $project->getId(), 'name' => $project->getName()],
                $this->projects,
            ),
            'centers' => array_map(
                static fn (FinancialResponsibilityCenterDTO $center): array => ['id' => $center->id, 'name' => $center->name],
                $this->responsibilityCenters,
            ),
        ];
    }

    /**
     * Состояние панели фильтров для острова.
     *
     * @return array{from: string, to: string, grouping: string, layout: string, show_meta: bool, project_ids: list<string>|null, center_ids: list<string>|null}
     */
    public function filters(): array
    {
        return [
            'from' => $this->from->format('Y-m-d'),
            'to' => $this->to->format('Y-m-d'),
            'grouping' => $this->grouping,
            'layout' => $this->layout,
            'show_meta' => $this->showMeta,
            'project_ids' => 'projects' === $this->layout && !$this->plural ? null : $this->selectedProjectIds,
            'center_ids' => $this->selectedResponsibilityCenterIds,
        ];
    }
}
