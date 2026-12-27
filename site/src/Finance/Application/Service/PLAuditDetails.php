<?php

declare(strict_types=1);

namespace App\Finance\Application\Service;

use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Facts\FactsProviderInterface;
use App\Finance\Report\PlReportCalculator;
use App\Finance\Report\PlReportPeriod;
use Ramsey\Uuid\Uuid;

final readonly class PLAuditDetails
{
    public function __construct(private PLAudit $audit, private PlReportCalculator $calculator)
    {
    }

    /**
     * @param list<PLCategory> $tree
     *
     * @return array<string,mixed>
     */
    public function formula(Company $company, array $tree, ?PLCategory $current, string $formula, string $code): array
    {
        if (strlen($formula) > 4096 || strlen($code) > 64) {
            throw new \DomainException('Слишком длинная формула или код.');
        }
        $draft = null === $current ? new PLCategory(Uuid::uuid7()->toString(), $company) : clone $current;
        $draft->setName('Проверяемая формула')->setCode($code)->setFormula($formula)->setType(PLCategoryType::KPI);
        if (null === $current) {
            $tree[] = $draft;
        } else {
            foreach ($tree as $index => $row) {
                if ($row === $current) {
                    $tree[$index] = $draft;
                }
            }
        }
        $result = $this->audit->inspect($tree, false);
        $result['issues'] = array_values(array_filter($result['issues'], static fn (array $issue): bool => 'error' === $issue['severity']));

        return $result;
    }

    /**
     * @param list<PLCategory> $tree
     *
     * @return array<string,mixed>
     */
    public function explain(Company $company, array $tree, PLCategory $selected): array
    {
        $result = $this->audit->inspect($tree, false);
        $result['effect'] = [];
        if (PLCategoryType::LEAF_INPUT !== $selected->getType()) {
            return $result;
        }
        foreach ($result['issues'] as $issue) {
            if ('error' === $issue['severity']) {
                return $result + ['warning' => 'Сначала исправьте ошибки расчёта в справочнике.'];
            }
        }
        $facts = new class((string) $selected->getId()) implements FactsProviderInterface {
            public float $probe = 0.0;

            public function __construct(private readonly string $id)
            {
            }

            public function value(Company $company, PlReportPeriod $period, PLCategory $category, ProjectDirection|array|null $projectDirection = null, string|array|null $responsibilityCenterId = null): float
            {
                return $category->getId() === $this->id ? $this->probe : 0.0;
            }
        };
        $calc = $this->calculator->withFacts($facts)->withTree($tree);
        $period = new PlReportPeriod(new \DateTimeImmutable('first day of this month'), new \DateTimeImmutable('last day of this month'), 'check');
        $before = $calc->calculate($company, $period);
        $facts->probe = 1.0;
        $after = $calc->calculate($company, $period);
        // Одна проба не измеряет доли и условия. Распространяем неопределённость по графу.
        $conditional = [];
        $affected = [(string) $selected->getId() => true];
        foreach ($tree as $category) {
            if (PLCategoryType::LEAF_INPUT !== $category->getType() && preg_match('/[<>!=*\/]|\b(?:IF|SAFE_DIV)\s*\(|\b(?:TAX_RATE|VAT_RATE|FX_DIFFERENCE)\b/i', (string) $category->getFormula())) {
                $conditional[(string) $category->getId()] = true;
            }
        }
        do {
            $n = count($conditional) + count($affected);
            foreach ($result['inputs'] as $id => $inputs) {
                foreach ($inputs as $input) {
                    if (isset($conditional[$input])) {
                        $conditional[$id] = true;
                    }
                    if (isset($affected[$input])) {
                        $affected[$id] = true;
                    }
                }
            }
        } while ($n !== count($conditional) + count($affected));
        $result['conditional'] = array_keys(array_intersect_key($conditional, $affected));
        $baseline = array_column($before->rows, 'rawValue', 'id');
        foreach ($after->rows as $row) {
            if (isset($conditional[$row->id])) {
                continue;
            }
            $delta = $row->rawValue - $baseline[$row->id];
            if (!is_finite($delta)) {
                return $result + ['warning' => 'Контрольный расчёт недоступен.'];
            }
            if ($row->id !== $selected->getId() && 0.0 !== $delta) {
                $result['effect'][$row->id] = $delta;
            }
        }

        return $result;
    }
}
