<?php

declare(strict_types=1);

namespace App\Finance\Facts;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Application\DTO\PLRegisterRow;
use App\Finance\Entity\PLCategory;
use App\Finance\Report\PlReportPeriod;

/** Снимок регистра по компании. Калькулятор запрашивает весь интервал или отдельные месяцы. */
final class PLSnapshotFacts implements FactsProviderInterface
{
    /** @var array<string,array<string,array{string,string}>> */
    private array $amounts = [];

    /** @param list<PLRegisterRow> $rows */
    public function __construct(array $rows)
    {
        foreach ($rows as $row) {
            if (null === $row->categoryId) {
                continue;
            }
            $month = substr($row->date, 0, 7);
            [$income,$expense] = $this->amounts[$row->categoryId][$month] ?? ['0', '0'];
            $this->amounts[$row->categoryId][$month] = [bcadd($income, $row->income, 2), bcadd($expense, $row->expense, 2)];
        }
    }

    public function value(Company $company, PlReportPeriod $period, PLCategory $category, ProjectDirection|array|null $projectDirection = null, string|array|null $responsibilityCenterId = null): float
    {
        $income = $expense = '0';
        foreach ($this->amounts[(string) $category->getId()] ?? [] as $month => [$in,$out]) {
            if ($month >= $period->from->format('Y-m') && $month <= $period->to->format('Y-m')) {
                $income = bcadd($income, $in, 2);
                $expense = bcadd($expense, $out, 2);
            }
        }

        return (float) $income - (float) $expense;
    }
}
