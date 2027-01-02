<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleDiagnostics;
use App\Cash\Application\DTO\CashAutoRulePreviewImpact;
use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\DTO\CashTransactionAutoRulePreviewResult;
use App\Cash\Domain\Policy\CashAutoRuleText;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO;
use App\Company\Entity\Company;
use App\Company\Facade\FinancialResponsibilityCenterFacade;

final readonly class CashAutoRulePreviewBuilder
{
    public function __construct(
        private CashTransactionAutoRuleRepository $ruleRepo,
        private FinancialResponsibilityCenterFacade $responsibilityCenterFacade,
        private CashAutoRuleMatcher $matcher,
        private CashAutoRuleApplicationPlanner $planner,
        private ?CashCategoryReviewQuery $categoryReviews = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function forTransaction(CashTransaction $transaction, ?CashTransactionAutoRuleSkipReason $skipReason = null): array
    {
        $skipReason ??= $this->matcher->getSkipReason($transaction);
        $match = null === $skipReason ? $this->matcher->match($transaction, array_values($this->ruleRepo->findActiveByCompany($transaction->getCompany()))) : null;
        $hasPairConflict = null !== $match && $this->planner->hasPairConflict($match);
        $plan = null !== $match && ($match->hasWinners() || $hasPairConflict) ? $this->planner->create($match, $transaction) : null;
        $labels = [];
        foreach ($this->responsibilityCenterFacade->getActiveChoices((string) $transaction->getCompany()->getId()) as $center) {
            $labels[$center->id] = $center->name;
        }

        return ['transaction' => $transaction, 'cardPayment' => $this->matcher->merchantEvidence($transaction), 'rule' => $match?->rule, 'match' => $match, 'conflictingRules' => $match->conflictingRules ?? [], 'conflicts' => $match->conflicts ?? [], 'skipReason' => $skipReason, 'plan' => $plan, 'responsibilityCenterLabels' => $labels];
    }

    /** @param iterable<CashTransaction> $transactions */
    public function forRule(
        CashTransactionAutoRule $rule,
        iterable $transactions,
        int $limit,
    ): CashTransactionAutoRulePreviewResult {
        // Старые дубли влияют на ранг до подтверждения. Сравниваем с копией без повторов.
        if ([] !== $rule->duplicateConditions()) {
            $rule = $rule->editableDraft();
            foreach ($rule->duplicateConditions() as $duplicate) {
                $rule->removeCondition($duplicate);
            }
        }

        $rows = [];
        $summary = [
            'scanned' => 0,
            'matched' => 0,
            'wouldChange' => 0,
            'noChange' => 0,
            'skipped' => 0,
            'conflicts' => 0,
        ];
        $changesByField = [
            'cashflowCategory' => 0,
            'projectDirection' => 0,
            'responsibilityCenterId' => 0,
            'counterparty' => 0,
        ];
        $byMonth = [];
        $byCurrency = [];
        $byCategory = [];
        $byProject = [];
        $byResponsibilityCenter = [];
        $activeRules = array_values($this->ruleRepo->findActiveByCompany($rule->getCompany()));
        $companyId = (string) $rule->getCompany()->getId();
        $proposedRules = $rule->isActive() ? [$rule] : [];
        $currentRule = null;
        $activeVersions = [];
        foreach ($activeRules as $active) {
            $activeVersions[(string) $active->getId()] = $active->getRevision();
            if ($active->getId() === $rule->getId()) {
                $currentRule = $active;
            } else {
                $proposedRules[] = $active;
            }
        }
        ksort($activeVersions);
        $impact = new CashAutoRulePreviewImpact();
        $rankReview = [];
        $suggestionRules = $this->ruleRepo->findSuggestionsByCompany($rule->getCompany());
        $diagnostics = new CashAutoRuleDiagnostics($rule, [...$activeRules, ...$suggestionRules]);
        $hasExclusions = $rule->getConditions()->exists(
            static fn ($key, CashTransactionAutoRuleCondition $condition): bool => CashTransactionAutoRuleConditionGroup::EXCLUSION === $condition->getGroup()
                || $condition->getOperator()->isNegativeText(),
        );
        $needsPairSnapshot = $this->planner->requiresPairSnapshot($activeRules) || $this->planner->requiresPairSnapshot($proposedRules);
        $activePairs = $needsPairSnapshot
            ? $this->responsibilityCenterFacade->getActivePairs($companyId, forAllocation: true)
            : [];
        $responsibilityCenterLabels = $needsPairSnapshot
            ? $this->responsibilityCenterLabels($activePairs)
            : $this->activeResponsibilityCenterLabels($companyId);

        foreach ($transactions as $transaction) {
            ++$summary['scanned'];
            $matchesDraft = $this->matcher->matches($rule, $transaction);
            $skipReason = $this->matcher->getSkipReason($transaction);
            if (null === $skipReason) {
                ++$diagnostics->eligible;
            }
            if (!$matchesDraft && $hasExclusions && $this->matcher->matches($rule, $transaction, ignorePurposeExclusions: true)) {
                $impact->record('excluded', $transaction);
            }
            if (!$matchesDraft && (null === $currentRule || !$this->matcher->matches($currentRule, $transaction))) {
                continue;
            }

            $before = $this->matcher->match($transaction, $activeRules);
            $match = $this->matcher->match($transaction, $proposedRules);
            if (null === $skipReason && $matchesDraft) {
                $overlappingSuggestions = array_filter(
                    $suggestionRules,
                    fn (CashTransactionAutoRule $suggestion): bool => $this->matcher->matches($suggestion, $transaction),
                );
                $diagnostics->record($transaction, $rule, [...$before->matchingRules, ...$overlappingSuggestions]);
            }
            if (null === $skipReason && count($match->matchingRules) > 1) {
                $ranked = $this->matcher->match($transaction, $match->matchingRules, compareRanking: true);
                $this->recordRankingComparison($impact, $transaction, $match, $ranked);
                $categoryId = $transaction->getCashflowCategory()?->getId();
                if (null !== $categoryId && null !== $this->categoryReviews) {
                    $current = $this->rankingTargetCategory($transaction, $match);
                    $candidate = $this->rankingTargetCategory($transaction, $ranked);
                    if ($current !== $candidate) {
                        $rankReview[(string) $transaction->getId()] = [
                            'transaction' => $transaction,
                            'category' => $categoryId,
                            'current' => $current,
                            'candidate' => $candidate,
                        ];
                    }
                    if (100 === count($rankReview)) {
                        $this->recordReviewedRanking($impact, $companyId, $rankReview);
                        $rankReview = [];
                    }
                }
            }
            $oldPlan = $this->applicationPlan($before, $transaction, $activePairs);
            $plan = $this->applicationPlan($match, $transaction, $activePairs);
            $impact->compare($transaction, $before, $match, $oldPlan, $plan, $skipReason, $responsibilityCenterLabels);
            if (!$matchesDraft) {
                $impact->record('oldOnly', $transaction);

                continue;
            }
            $impact->record('matched', $transaction);
            ++$summary['matched'];
            $wouldChange = null !== $plan && $plan->hasChanges();
            $hasConflict = $match->hasConflict();
            $skipped = null !== $skipReason;

            ++$summary[$wouldChange ? 'wouldChange' : 'noChange'];
            $summary['skipped'] += (int) $skipped;
            $summary['conflicts'] += (int) $hasConflict;
            foreach (array_keys($plan->changes ?? []) as $field) {
                if (array_key_exists($field, $changesByField)) {
                    ++$changesByField[$field];
                }
            }

            $resultCategory = null !== $plan && array_key_exists('cashflowCategory', $plan->changes)
                ? $plan->cashflowCategory
                : $transaction->getCashflowCategory();
            $resultProject = null !== $plan && array_key_exists('projectDirection', $plan->changes)
                ? $plan->projectDirection
                : $transaction->getProjectDirection();
            $resultResponsibilityCenterId = null !== $plan && array_key_exists('responsibilityCenterId', $plan->changes)
                ? $plan->responsibilityCenterId
                : $transaction->getResponsibilityCenterId();

            $this->incrementBreakdown(
                $byMonth,
                $transaction->getOccurredAt()->format('Y-m'),
                $transaction->getOccurredAt()->format('m.Y'),
                $wouldChange,
                $hasConflict,
                $skipped,
            );
            $this->incrementBreakdown(
                $byCurrency,
                $transaction->getCurrency(),
                $transaction->getCurrency(),
                $wouldChange,
                $hasConflict,
                $skipped,
            );
            $this->incrementBreakdown(
                $byCategory,
                (string) ($resultCategory?->getId() ?? '__none__'),
                $resultCategory?->getName() ?? 'Не задано',
                $wouldChange,
                $hasConflict,
                $skipped,
            );
            $this->incrementBreakdown(
                $byProject,
                (string) ($resultProject?->getId() ?? '__none__'),
                $resultProject?->getName() ?? 'Не задано',
                $wouldChange,
                $hasConflict,
                $skipped,
            );
            $this->incrementBreakdown(
                $byResponsibilityCenter,
                $resultResponsibilityCenterId ?? '__none__',
                null === $resultResponsibilityCenterId
                    ? 'Не задано'
                    : ($responsibilityCenterLabels[$resultResponsibilityCenterId] ?? $resultResponsibilityCenterId),
                $wouldChange,
                $hasConflict,
                $skipped,
            );

            if (count($rows) >= $limit) {
                continue;
            }

            $rows[] = [
                'transaction' => $transaction,
                'skipReason' => $skipReason,
                'match' => $match,
                'plan' => $plan,
            ];
        }

        $this->recordReviewedRanking($impact, $companyId, $rankReview);
        krsort($byMonth, \SORT_STRING);
        ksort($byCurrency, \SORT_STRING);
        uasort($byCategory, static fn (array $left, array $right): int => strnatcmp(mb_strtolower($left['label']), mb_strtolower($right['label'])));
        uasort($byProject, static fn (array $left, array $right): int => strnatcmp(mb_strtolower($left['label']), mb_strtolower($right['label'])));
        uasort($byResponsibilityCenter, static fn (array $left, array $right): int => strnatcmp(mb_strtolower($left['label']), mb_strtolower($right['label'])));

        return new CashTransactionAutoRulePreviewResult(
            $rows,
            $summary,
            $changesByField,
            array_values($byMonth),
            array_values($byCurrency),
            array_values($byCategory),
            array_values($byProject),
            array_values($byResponsibilityCenter),
            $responsibilityCenterLabels,
            $activeVersions,
            $impact,
            $diagnostics,
        );
    }

    private function recordRankingComparison(
        CashAutoRulePreviewImpact $impact,
        CashTransaction $transaction,
        CashTransactionAutoRuleMatchResult $current,
        CashTransactionAutoRuleMatchResult $candidate,
    ): void {
        $differences = [];
        $changedConflict = false;
        foreach (CashAutoRulePreviewImpact::FIELDS as $field => $label) {
            if (($current->winners[$field] ?? null) === ($candidate->winners[$field] ?? null)
                && ($current->conflicts[$field] ?? []) === ($candidate->conflicts[$field] ?? [])) {
                continue;
            }
            $before = ($current->winners[$field] ?? null)?->getName() ?? 'конфликт';
            $after = ($candidate->winners[$field] ?? null)?->getName() ?? 'конфликт';
            $differences[] = $label.' — '.$before.' → '.$after;
            $changedConflict = $changedConflict || isset($current->conflicts[$field]) || isset($candidate->conflicts[$field]);
        }
        if ([] !== $differences) {
            $impact->record('ranking_changed', $transaction, implode(', ', $differences));
            if ($changedConflict) {
                $impact->record('ranking_conflict_changed', $transaction, implode(', ', $differences));
            }
        }
    }

    private function rankingTargetCategory(CashTransaction $transaction, CashTransactionAutoRuleMatchResult $match): ?string
    {
        $rule = $match->winners['cashflowCategory'] ?? null;

        return null !== $rule && null === CashTransactionAutoRuleTargetValidator::categoryIssue($rule, $transaction->getDirection())
            ? $rule->getCashflowCategory()?->getId()
            : null;
    }

    /** @param array<string, array{transaction: CashTransaction, category: string, current: ?string, candidate: ?string}> $cases */
    private function recordReviewedRanking(CashAutoRulePreviewImpact $impact, string $companyId, array $cases): void
    {
        if ([] === $cases || null === $this->categoryReviews) {
            return;
        }

        $categories = [];
        foreach ($cases as $id => $case) {
            $categories[$id] = $case['category'];
        }
        foreach (array_keys($this->categoryReviews->currentVerdicts($companyId, $categories)) as $id) {
            if (!isset($cases[$id])) {
                continue;
            }
            $case = $cases[$id];
            $impact->record('ranking_reviewed', $case['transaction']);
            if ($case['current'] === $case['category']) {
                $impact->record('ranking_reviewed_current', $case['transaction']);
            }
            if ($case['candidate'] === $case['category']) {
                $impact->record('ranking_reviewed_candidate', $case['transaction']);
            }
        }
    }

    /**
     * @param iterable<CashTransaction> $transactions
     * @param array<string, string> $candidates Proposed active candidates for this merchant spelling
     *
     * @return array{summary: array{scanned: int}, impact: CashAutoRulePreviewImpact}
     */
    public function forMerchantAlias(Company $company, iterable $transactions, string $merchant, array $candidates): array
    {
        $key = CashAutoRuleText::normalize($merchant);
        $rules = array_values($this->ruleRepo->findActiveByCompany($company));
        $pairs = $this->planner->requiresPairSnapshot($rules)
            ? $this->responsibilityCenterFacade->getActivePairs((string) $company->getId(), forAllocation: true)
            : [];
        $labels = $this->responsibilityCenterLabels($pairs);
        $impact = new CashAutoRulePreviewImpact();
        $scanned = 0;
        $sampled = 0;

        foreach ($transactions as $transaction) {
            if (++$sampled > 2000) {
                break;
            }
            if (($transaction->getCardPayment()['merchantKey'] ?? null) !== $key) {
                continue;
            }

            ++$scanned;
            $before = $this->matcher->match($transaction, $rules);
            $after = $this->matcher->match($transaction, $rules, $candidates);
            $impact->compare(
                $transaction, $before, $after,
                $this->applicationPlan($before, $transaction, $pairs),
                $this->applicationPlan($after, $transaction, $pairs),
                $this->matcher->getSkipReason($transaction), $labels,
            );
            if ($scanned >= 50) {
                break;
            }
        }

        return ['summary' => ['scanned' => $scanned], 'impact' => $impact];
    }

    /** @param list<FinancialResponsibilityCenterProjectDTO> $pairs */
    private function applicationPlan(CashTransactionAutoRuleMatchResult $match, CashTransaction $transaction, array $pairs): ?CashTransactionAutoRuleApplicationPlan
    {
        return $match->hasWinners() || $this->planner->hasPairConflict($match)
            ? $this->planner->create($match, $transaction, $pairs)
            : null;
    }

    /**
     * @param array<string, array{key: string, label: string, matched: int, wouldChange: int, conflicts: int, skipped: int}> $breakdown
     */
    private function incrementBreakdown(
        array &$breakdown,
        string $key,
        string $label,
        bool $wouldChange,
        bool $hasConflict,
        bool $skipped,
    ): void {
        $breakdown[$key] ??= [
            'key' => $key,
            'label' => $label,
            'matched' => 0,
            'wouldChange' => 0,
            'conflicts' => 0,
            'skipped' => 0,
        ];
        ++$breakdown[$key]['matched'];
        $breakdown[$key]['wouldChange'] += (int) $wouldChange;
        $breakdown[$key]['conflicts'] += (int) $hasConflict;
        $breakdown[$key]['skipped'] += (int) $skipped;
    }

    /**
     * @param list<FinancialResponsibilityCenterProjectDTO> $activePairs
     *
     * @return array<string, string>
     */
    private function responsibilityCenterLabels(array $activePairs): array
    {
        $labels = [];
        foreach ($activePairs as $pair) {
            if (null !== $pair->responsibilityCenterName) {
                $labels[$pair->responsibilityCenterId] = $pair->responsibilityCenterName;
            }
        }

        return $labels;
    }

    /** @return array<string, string> */
    private function activeResponsibilityCenterLabels(string $companyId): array
    {
        $labels = [];
        foreach ($this->responsibilityCenterFacade->getActiveChoices($companyId) as $center) {
            $labels[$center->id] = $center->name;
        }

        return $labels;
    }
}
