<?php

declare(strict_types=1);

namespace App\Finance\Report;

use App\Company\Entity\Company;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLValueFormat;
use App\Finance\Repository\PLCategoryRepository;

/**
 * Переход из ячейки отчёта ОПиУ в журнал «Документы ОПиУ → Операции»: ссылка есть только там, где
 * итог журнала по её фильтрам равен сумме ячейки. Отчёт складывает регистр проведённых документов по
 * дате документа, проекту с вложенными и ЦФО операции (или шапки) — журнал фильтрует теми же полями,
 * но по одному проекту без вложенных и одному ЦФО.
 */
final readonly class PlReportDrilldown
{
    public function __construct(private PLCategoryRepository $categories)
    {
    }

    /**
     * Строки-суммы операций журнала: статья ввода с кодом (её значение — регистр по коду) или группа без
     * формулы, где всё дерево — такие же строки с весом 1. Формулы, KPI, веса и неденежные — без перехода.
     *
     * @return list<string> id статей
     */
    public function rows(Company $company): array
    {
        /** @var list<PLCategory> $all */
        $all = $this->categories->findBy(['company' => $company]);
        // Дети — по ссылке на родителя в памяти: getChildren() у каждой статьи стоил бы запроса.
        $children = [];
        foreach ($all as $category) {
            $children[(string) $category->getParent()?->getId()][] = $category;
        }
        $memo = [];
        $ids = [];
        foreach ($all as $category) {
            if ($this->isSumOfOperations($category, $children, $memo)) {
                $ids[] = (string) $category->getId();
            }
        }

        return $ids;
    }

    /**
     * Фильтры журнала для каждой колонки (`null` — перехода нет) и причина, если отбор отчёта журналом не
     * выразить. Статью и «включая вложенные» добавляет остров.
     *
     * @return array{columns: array<string, array<string, string>|null>, hint: string|null}
     */
    public function columns(PlReportPreviewParams $params, PlReportPreview $report): array
    {
        [$center, $centerHint] = $this->centerScope($params->selectedResponsibilityCenterIds);
        $filter = static fn (\DateTimeImmutable $from, \DateTimeImmutable $to, ?array $project): ?array => null === $center || null === $project ? null : [
            'dateFrom' => $from->format('Y-m-d'),
            'dateTo' => $to->format('Y-m-d'),
            'status' => DocumentStatus::ACTIVE->value,
            ...$project,
            ...$center,
        ];
        $columns = [];

        if (null !== $report->periods) {
            [$project, $projectHint] = $this->projectScope($params);
            foreach ($report->periods as $period) {
                $columns[$period->id] = $filter($period->from, $period->to, $project);
            }

            return ['columns' => $columns, 'hint' => $centerHint ?? $projectHint];
        }

        $parents = $this->parentIds($params);
        $hasNested = false;
        foreach ($report->projects as $column) {
            $leaf = !isset($parents[$column['id']]);
            $hasNested = $hasNested || !$leaf;
            $columns[$column['id']] = $filter($params->from, $params->to, $leaf ? ['projectDirection' => $column['id']] : null);
        }
        // Без нового отбора «Итого» — сумма колонок: вложенный проект в ней посчитан и в своей колонке, и в родителе.
        [$total, $totalHint] = $params->plural ? $this->projectScope($params) : [$hasNested ? null : [], null];
        $columns['_total'] = $filter($params->from, $params->to, $total);

        return ['columns' => $columns, 'hint' => $centerHint ?? $totalHint];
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
        $parents = $this->parentIds($params);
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
    private function parentIds(PlReportPreviewParams $params): array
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
