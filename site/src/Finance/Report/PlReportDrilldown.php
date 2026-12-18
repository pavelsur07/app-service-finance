<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Company\Entity\Company;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLValueFormat;
use App\Finance\Repository\DocumentOperationRepository;
use App\Finance\Repository\PLCategoryRepository;

/**
 * Переход из ячейки отчёта ОПиУ в журнал «Документы ОПиУ → Операции»: ссылка есть только там, где
 * «Результат» журнала по её фильтрам равен сумме ячейки. Отчёт складывает регистр проведённых документов
 * по дате документа, проекту с вложенными и ЦФО операции (или шапки); журнал фильтрует теми же полями,
 * но по одному проекту без вложенных и одному ЦФО, и показывает операции, которых в регистре нет.
 */
final readonly class PlReportDrilldown
{
    public function __construct(
        private PLCategoryRepository $categories,
        private DocumentOperationRepository $operations,
    ) {
    }

    /**
     * @return array{
     *   rows: list<string>,
     *   columns: array<string, array{filter: array<string, string>, skip: list<string>}|null>,
     *   hint: string|null,
     * } `rows` — строки-суммы операций; `columns` — фильтры журнала колонки (`null` — перехода нет) и строки,
     *   которым в этой колонке переход не дан; `hint` — почему части ссылок нет
     */
    public function build(Company $company, PlReportPreviewParams $params, PlReportPreview $report): array
    {
        /** @var list<PLCategory> $all */
        $all = $this->categories->findBy(['company' => $company]);
        $parentOf = [];
        $children = [];
        foreach ($all as $category) {
            $parentId = $category->getParent()?->getId();
            $parentOf[(string) $category->getId()] = $parentId;
            // Дети — по ссылке на родителя в памяти: getChildren() у каждой статьи стоил бы запроса.
            $children[(string) $parentId][] = $category;
        }
        $memo = [];
        $rows = [];
        foreach ($all as $category) {
            if ($this->isSumOfOperations($category, $children, $memo)) {
                $rows[] = (string) $category->getId();
            }
        }

        [$from, $to] = $params->from > $params->to ? [$params->to, $params->from] : [$params->from, $params->to];
        [$columns, $hints] = $this->columns($params, $report, $from, $to);

        // Операции разложены по дням один раз: колонка смотрит только свои дни, а не все операции периода.
        $byDay = [];
        if ([] !== array_filter($columns)) {
            foreach ($this->operations->findOutsidePlReport((string) $company->getId(), $from, $to) as $operation) {
                $byDay[$operation['date']][] = $operation;
            }
        }
        $skipped = false;
        foreach ($columns as $id => $column) {
            if (null === $column) {
                continue;
            }
            $skip = [];
            foreach ($this->days($column['filter'], $byDay) as $operation) {
                if ($this->matches($column['filter'], $operation)) {
                    for ($category = $operation['categoryId']; null !== $category && !isset($skip[$category]); $category = $parentOf[$category] ?? null) {
                        $skip[$category] = true;
                    }
                }
            }
            $columns[$id]['skip'] = array_keys($skip);
            $skipped = $skipped || [] !== $skip;
        }
        if ($skipped) {
            $hints[] = 'Часть сумм без перехода: в периоде есть операции без проекта или на статье-группе — в отчёт они не входят, а журнал их покажет.';
        }

        return ['rows' => $rows, 'columns' => $columns, 'hint' => [] === $hints ? null : implode(' ', array_unique($hints))];
    }

    /**
     * @return array{0: array<string, array{filter: array<string, string>, skip: list<string>}|null>, 1: list<string>}
     */
    private function columns(PlReportPreviewParams $params, PlReportPreview $report, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        [$center, $centerHint] = $this->centerScope($params->selectedResponsibilityCenterIds);
        $column = static fn (\DateTimeImmutable $from, \DateTimeImmutable $to, ?array $project): ?array => null === $center || null === $project ? null : ['filter' => [
            'dateFrom' => $from->format('Y-m-d'),
            'dateTo' => $to->format('Y-m-d'),
            'status' => DocumentStatus::ACTIVE->value,
            ...$project,
            ...$center,
        ], 'skip' => []];
        $hints = null === $centerHint ? [] : [$centerHint];
        $columns = [];

        if (null !== $report->periods) {
            [$project, $projectHint] = $this->projectScope($params);
            foreach ($report->periods as $period) {
                $columns[$period->id] = $column($period->from, $period->to, $project);
            }

            return [$columns, null === $projectHint ? $hints : [...$hints, $projectHint]];
        }

        $parents = $this->parentProjectIds($params);
        $hasNested = false;
        foreach ($report->projects as $project) {
            $leaf = !isset($parents[$project['id']]);
            $hasNested = $hasNested || !$leaf;
            $columns[$project['id']] = $column($from, $to, $leaf ? ['projectDirection' => $project['id']] : null);
        }
        // Без нового отбора «Итого» — сумма колонок: вложенный проект в ней посчитан и в своей колонке, и в родителе.
        [$total, $totalHint] = $params->plural ? $this->projectScope($params) : [$hasNested ? null : [], null];
        $columns['_total'] = $column($from, $to, $total);
        // Колонки проектов фильтруются по одному проекту сами: несколько выбранных мешают только «Итого».
        if (null !== $totalHint && null !== $center) {
            $hints[] = 'Из «Итого» перейти к операциям нельзя: журнал фильтрует по одному проекту без вложенных.';
        }
        if ($hasNested && null !== $center) {
            $hints[] = sprintf(
                'Колонки проектов с вложенными проектами%s без перехода: журнал фильтрует по одному проекту без вложенных.',
                null === $total && null === $totalHint ? ' и «Итого»' : '',
            );
        }

        return [$columns, $hints];
    }

    /**
     * Операции вне отчёта за дни колонки.
     *
     * @param array<string, string> $filter
     * @param array<string, list<array{date: string, categoryId: string, projectId: string|null, centerId: string|null}>> $byDay
     *
     * @return iterable<array{date: string, categoryId: string, projectId: string|null, centerId: string|null}>
     */
    private function days(array $filter, array $byDay): iterable
    {
        if ([] === $byDay) {
            return;
        }
        $end = new \DateTimeImmutable($filter['dateTo']);
        for ($day = new \DateTimeImmutable($filter['dateFrom']); $day <= $end; $day = $day->modify('+1 day')) {
            yield from $byDay[$day->format('Y-m-d')] ?? [];
        }
    }

    /**
     * Попадёт ли операция вне отчёта в журнал колонки: дата в колонке, проект и ЦФО — если колонка их фильтрует.
     *
     * @param array<string, string> $filter
     * @param array{date: string, categoryId: string, projectId: string|null, centerId: string|null} $operation
     */
    private function matches(array $filter, array $operation): bool
    {
        return $operation['date'] >= $filter['dateFrom'] && $operation['date'] <= $filter['dateTo']
            && (!isset($filter['projectDirection']) || $filter['projectDirection'] === $operation['projectId'])
            && (!isset($filter['responsibilityCenter']) || $filter['responsibilityCenter'] === $operation['centerId']);
    }

    /**
     * @param list<string>|null $ids отбор отчёта: `null` — все ЦФО (и суммы без ЦФО)
     *
     * @return array{0: array<string, string>|null, 1: string|null} фильтр журнала (`null` — не выразить) и причина
     */
    private function centerScope(?array $ids): array
    {
        return match (true) {
            null === $ids => [[], null],
            1 === \count($ids) => [['responsibilityCenter' => $ids[0]], null],
            [] === $ids => [null, null],
            default => [null, 'Переход к операциям недоступен: выбрано несколько ЦФО, а журнал фильтрует по одному. Оставьте один ЦФО или выберите все.'],
        };
    }

    /**
     * Отчёт берёт проект вместе с вложенными, журнал — ровно один проект.
     *
     * @return array{0: array<string, string>|null, 1: string|null} фильтр журнала (`null` — не выразить) и причина
     */
    private function projectScope(PlReportPreviewParams $params): array
    {
        $ids = $params->selectedProjectIds;
        if (null === $ids) {
            return [[], null];
        }
        if ([] === $ids) {
            return [null, null];
        }
        if (\count($ids) > 1) {
            return [null, 'Переход к операциям недоступен: выбрано несколько проектов, а журнал фильтрует по одному. Оставьте один проект или выберите все.'];
        }
        $parents = $this->parentProjectIds($params);
        foreach ($params->projects as $project) {
            if ((string) $project->getId() === $ids[0] && isset($parents[$ids[0]])) {
                return [null, sprintf('Переход к операциям недоступен: у проекта «%s» есть вложенные проекты, а журнал фильтрует по одному проекту.', $project->getName())];
            }
        }

        return [['projectDirection' => $ids[0]], null];
    }

    /**
     * Проекты, у которых есть вложенные: справочник отчёта — все проекты компании, ссылки на родителя уже в памяти.
     *
     * @return array<string, true>
     */
    private function parentProjectIds(PlReportPreviewParams $params): array
    {
        $ids = [];
        foreach ($params->projects as $project) {
            $parentId = $project->getParent()?->getId();
            if (null !== $parentId) {
                $ids[$parentId] = true;
            }
        }

        return $ids;
    }

    /**
     * Строка-сумма операций журнала: статья ввода с кодом (её значение — регистр по коду) или группа без
     * формулы, где всё дерево — такие же строки с весом 1. Формулы, KPI, веса и неденежные — без перехода.
     *
     * @param array<string, list<PLCategory>> $childrenByParent
     * @param array<string, bool> $memo
     */
    private function isSumOfOperations(PLCategory $category, array $childrenByParent, array &$memo): bool
    {
        $id = (string) $category->getId();
        if (isset($memo[$id])) {
            return $memo[$id];
        }
        $memo[$id] = false; // цикл в дереве — не сумма

        $children = $childrenByParent[$id] ?? [];
        $result = PLValueFormat::MONEY === $category->getFormat() && match ($category->getType()) {
            // Значение статьи ввода — регистр по её коду, вложенные в неё не входят.
            PLCategoryType::LEAF_INPUT => '' !== (string) $category->getCode() && [] === $children,
            PLCategoryType::SUBTOTAL => '' === trim((string) $category->getFormula()) && [] !== $children
                && [] === array_filter($children, fn (PLCategory $child): bool => 0 !== bccomp($child->getWeightInParent(), '1', 4) || !$this->isSumOfOperations($child, $childrenByParent, $memo)),
            PLCategoryType::KPI => false,
        };

        return $memo[$id] = $result;
    }
}
