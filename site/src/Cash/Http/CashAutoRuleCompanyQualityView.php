<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashAutoRuleCoverage;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;

/** Качество автоправил компании: покрытие по валюте и направлению и итоги расчётов за период. */
final readonly class CashAutoRuleCompanyQualityView
{
    /** @param list<CashAutoRuleCoverage> $coverage */
    public function __construct(
        public CashAutoRuleQualityPeriod $period,
        public array $coverage,
        public int $observed,
        public int $noMatch,
        public int $categoryConflict,
        public ?\DateTimeImmutable $observedSince,
    ) {
    }
}
