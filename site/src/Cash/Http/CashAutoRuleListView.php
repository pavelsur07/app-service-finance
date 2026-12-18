<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use Pagerfanta\Pagerfanta;

/** Страница списка автоправил: правила, их показатели и подсказки, нормализованные фильтры. */
final readonly class CashAutoRuleListView
{
    /**
     * @param Pagerfanta<CashTransactionAutoRule> $pager
     * @param list<CashTransactionAutoRule> $items
     * @param array<string, array<int, CashAutoRuleQualityCounts>> $counts по правилу и убывающей версии; текущая версия есть всегда
     * @param array<string, ?string> $categoryIssues
     * @param array<string, string> $usage
     * @param array<string, string> $centerLabels id => «Имя [КОД]» действующих ЦФО
     * @param list<CashflowCategory> $categories
     * @param array{category: ?string, includeChildren: ?string, action: ?string, operationType: ?string, status: string, q: string, from: string, to: string} $filters
     */
    public function __construct(
        public Pagerfanta $pager,
        public array $items,
        public array $counts,
        public array $categoryIssues,
        public array $usage,
        public bool $hasAnyRule,
        public CashAutoRuleQualityPeriod $period,
        public ?\DateTimeImmutable $observedSince,
        public array $centerLabels,
        public array $categories,
        public array $filters,
    ) {
    }
}
