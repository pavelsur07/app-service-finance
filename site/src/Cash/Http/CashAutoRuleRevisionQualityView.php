<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use Pagerfanta\Pagerfanta;

/** Качество одной версии правила: показатели и операции выбранного показателя за период. */
final readonly class CashAutoRuleRevisionQualityView
{
    /**
     * @param Pagerfanta<array{id: string, occurred_at: string, description: ?string, amount: string, currency: string}> $pager
     */
    public function __construct(
        public CashTransactionAutoRule $rule,
        public int $revision,
        public CashAutoRuleQualityMetric $metric,
        public CashAutoRuleQualityPeriod $period,
        public CashAutoRuleQualityCounts $counts,
        public ?\DateTimeImmutable $observedSince,
        public bool $canSearchExclusion,
        public Pagerfanta $pager,
    ) {
    }
}
