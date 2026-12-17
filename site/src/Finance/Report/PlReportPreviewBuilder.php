<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Company\Entity\Company;

/** Отчёт ОПиУ по разобранным параметрам: сетка периодов или сравнение проектов. */
final readonly class PlReportPreviewBuilder
{
    public function __construct(
        private PlReportGridBuilder $grid,
        private PlReportProjectsCompareBuilder $projectsCompare,
    ) {
    }

    public function build(Company $company, PlReportPreviewParams $params): PlReportPreview
    {
        if ('projects' === $params->layout) {
            $report = $this->projectsCompare->build(
                $company,
                $params->from,
                $params->to,
                $params->comparedProjects(),
                $params->overheadProject(),
                $params->selectedResponsibilityCenterIds,
                $params->plural,
            );

            return new PlReportPreview(
                null,
                array_values($report['projects']),
                array_values($report['rows']),
                $report['rawValues'],
                $report['formats'],
                array_values($report['warnings']),
            );
        }

        $report = $this->grid->build(
            $company,
            $params->from,
            $params->to,
            $params->grouping,
            $params->projectFilter(),
            $params->selectedResponsibilityCenterIds,
        );

        return new PlReportPreview(
            array_values($report['periods']),
            [],
            array_values($report['rows']),
            $report['rawValues'],
            $report['formats'],
            array_values($report['warnings']),
        );
    }
}
