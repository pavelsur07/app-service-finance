<?php

declare(strict_types=1);

namespace App\Cash\Http;

use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Application\Service\AutoRule\CashRulePhraseRefinement;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\CashAutoRuleFilterException;
use App\Cash\Exception\CashAutoRuleNotFoundException;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use Pagerfanta\Pagerfanta;

/** Страницы качества автоправил для JSON API раздела: правило по версии, компания, операции покрытия. */
final readonly class CashAutoRuleQualityPage
{
    public function __construct(
        private CashTransactionAutoRuleRepository $rules,
        private CashAutoRuleQualityQuery $quality,
    ) {
    }

    public function revision(string $companyId, string $ruleId, int $revision, CashAutoRuleQualityMetric $metric, string $from, string $to, int $page): CashAutoRuleRevisionQualityView
    {
        $rule = $this->rules->findOneByIdAndCompanyId($ruleId, $companyId) ?? throw new CashAutoRuleNotFoundException();
        if ($revision < 1 || $revision > $rule->getRevision()) {
            throw new CashAutoRuleNotFoundException();
        }
        $period = CashAutoRuleQualityPeriod::fromStrings($from, $to);
        // Каноническая форма: аудит хранит id строкой, адрес может прийти в верхнем регистре.
        $ruleId = (string) $rule->getId();

        return new CashAutoRuleRevisionQualityView(
            $rule,
            $revision,
            $metric,
            $period,
            $this->quality->summarize($companyId, [$ruleId], $period)[$ruleId][$revision] ?? new CashAutoRuleQualityCounts(),
            match ($metric) {
                CashAutoRuleQualityMetric::CONFLICTS => $this->quality->observedSince($companyId),
                CashAutoRuleQualityMetric::MATCHED => $this->quality->evaluationObservedSince($companyId),
                default => null,
            },
            CashAutoRuleQualityMetric::CORRECTED === $metric && $revision === $rule->getRevision()
                && null !== CashRulePhraseRefinement::target($rule),
            $this->quality->operations($companyId, $ruleId, $revision, $metric, $period, max(1, $page)),
        );
    }

    public function company(string $companyId, string $from, string $to): CashAutoRuleCompanyQualityView
    {
        $period = CashAutoRuleQualityPeriod::fromStrings($from, $to);
        $coverage = $this->quality->coverage($companyId, $period);

        return new CashAutoRuleCompanyQualityView(
            $period,
            $coverage,
            array_sum(array_column($coverage, 'observed')),
            array_sum(array_column($coverage, 'noMatch')),
            array_sum(array_column($coverage, 'categoryConflict')),
            $this->quality->evaluationObservedSince($companyId),
        );
    }

    /**
     * Операции покрытия; валюта и направление — из ссылки отчёта, пустые — без отбора.
     *
     * @return Pagerfanta<array{id: string, occurred_at: string, description: ?string, amount: string, currency: string}>
     */
    public function coverageOperations(string $companyId, CashAutoRuleCoverageMetric $metric, CashAutoRuleQualityPeriod $period, string $currency, string $direction, int $page): Pagerfanta
    {
        $parsedDirection = CashDirection::tryFrom($direction);
        if (('' !== $currency && !preg_match('/^[A-Z]{3}$/D', $currency)) || ('' !== $direction && null === $parsedDirection)) {
            throw new CashAutoRuleFilterException('Укажите валюту и направление из отчёта.');
        }

        return $this->quality->coverageOperations($companyId, $period, $metric, max(1, $page), '' === $currency ? null : $currency, $parsedDirection);
    }
}
