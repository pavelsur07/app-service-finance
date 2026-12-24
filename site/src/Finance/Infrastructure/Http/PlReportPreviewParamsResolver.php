<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Finance\Report\PlReportPreviewParams;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Адрес отчёта ОПиУ → параметры. Списки (`projectDirectionIds[]`, `responsibilityCenterIds[]` с маркерами
 * `*FiltersPresent`), `projectFiltersPresent=all` — все проекты, и прежние одиночные `projectDirectionId` / `responsibilityCenterId`; чужие и
 * неизвестные id отбрасываются, неверные даты и режимы заменяются значениями по умолчанию.
 */
final readonly class PlReportPreviewParamsResolver
{
    public function __construct(
        private CompanyFacade $companies,
        private FinancialResponsibilityCenterFacade $responsibilityCenters,
    ) {
    }

    /** @param InputBag<string> $query */
    public function resolve(string $companyId, InputBag $query): PlReportPreviewParams
    {
        $projects = $this->companies->listProjectDirectionEntities($companyId, treeOrder: true);
        $centers = $this->responsibilityCenters->getActiveChoices($companyId);
        $projectIds = array_map(static fn ($project): string => (string) $project->getId(), $projects);
        $centerIds = array_map(static fn ($center): string => $center->id, $centers);

        $bothPresent = $query->getBoolean('dimensionFiltersPresent');
        // «Все» без перечня id: ссылка включает и проекты, созданные позже, а «Итого» по проектам не удваивает вложенные.
        $allProjects = 'all' === $query->get('projectFiltersPresent');
        $projectListPresent = !$allProjects && ($bothPresent || $query->getBoolean('projectFiltersPresent') || $query->has('projectDirectionIds'));
        $centerListPresent = $bothPresent || $query->getBoolean('responsibilityCenterFiltersPresent') || $query->has('responsibilityCenterIds');
        $plural = $projectListPresent || $centerListPresent || ($allProjects && ([] !== $projects || [] !== $centers));

        $singleProjectId = $allProjects ? '' : (string) $query->get('projectDirectionId', '');
        $selectedProjectIds = $projectListPresent
            ? $this->selectedIds($query, 'projectDirectionIds', $projectIds)
            : $this->singleChoice($singleProjectId, $projectIds);
        $selectedCenterIds = $centerListPresent
            ? $this->selectedIds($query, 'responsibilityCenterIds', $centerIds)
            : $this->singleChoice((string) $query->get('responsibilityCenterId', ''), $centerIds);

        $grouping = (string) $query->get('grouping', 'month');
        [$from, $to] = $this->period($query->get('from'), $query->get('to'));

        return new PlReportPreviewParams(
            from: $from,
            to: $to,
            grouping: \in_array($grouping, ['day', 'week', 'month', 'quarter'], true) ? $grouping : 'month',
            layout: 'projects' === $query->get('layout') ? 'projects' : 'periods',
            showMeta: $query->getBoolean('show_meta'),
            plural: $plural,
            projects: $projects,
            responsibilityCenters: $centers,
            selectedProjectIds: $selectedProjectIds,
            selectedResponsibilityCenterIds: $selectedCenterIds,
            // Метаданные JSON исторически повторяют и неизвестный одиночный id проекта.
            legacyProjectId: $plural ? $this->onlyId($selectedProjectIds) : ('' !== $singleProjectId ? $singleProjectId : null),
            legacyResponsibilityCenterId: $this->onlyId($selectedCenterIds),
        );
    }

    /**
     * @param InputBag<string> $query
     * @param list<string> $availableIds
     *
     * @return list<string>|null в порядке справочника; null — без ограничения
     */
    private function selectedIds(InputBag $query, string $name, array $availableIds): ?array
    {
        $selected = array_values(array_intersect($availableIds, array_filter((array) ($query->all()[$name] ?? []), is_string(...))));

        // Выбраны все доступные — фильтра нет: в отчёт входят и суммы без проекта или ЦФО.
        return [] !== $availableIds && \count($selected) === \count($availableIds) ? null : $selected;
    }

    /**
     * @param list<string> $availableIds
     *
     * @return list<string>|null
     */
    private function singleChoice(string $id, array $availableIds): ?array
    {
        return \in_array($id, $availableIds, true) ? [$id] : null;
    }

    /** @param list<string>|null $ids */
    private function onlyId(?array $ids): ?string
    {
        return 1 === \count($ids ?? []) ? $ids[0] : null;
    }

    /**
     * По умолчанию — с 1 января по последний день текущего квартала.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    private function period(?string $from, ?string $to): array
    {
        $today = new \DateTimeImmutable('today');
        $year = (int) $today->format('Y');
        $quarterLastMonth = (int) ceil((int) $today->format('n') / 3) * 3;

        return [
            $this->date($from) ?? $today->setDate($year, 1, 1),
            $this->date($to) ?? $today->setDate($year, $quarterLastMonth, 1)->modify('last day of this month'),
        ];
    }

    private function date(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($value))->setTime(0, 0);
        } catch (\DateMalformedStringException) {
            return null;
        }
    }
}
