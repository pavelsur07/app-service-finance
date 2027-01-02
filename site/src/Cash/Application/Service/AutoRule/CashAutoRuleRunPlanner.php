<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\DTO\CashTransactionAutoRuleProvenance;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRulePairIssue;
use App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO;

final readonly class CashAutoRuleRunPlanner
{
    public function __construct(
        private CashAutoRuleMatcher $matcher,
        private CashAutoRuleApplicationPlanner $planner,
        private CashTransactionAutoRuleProvenanceResolver $provenance,
    ) {
    }

    /**
     * @param list<CashTransactionAutoRule> $rules
     * @param list<FinancialResponsibilityCenterProjectDTO>|null $pairs
     * @param list<string> $ruleIds
     *
     * @return array{plan: ?CashTransactionAutoRuleApplicationPlan, match: ?CashTransactionAutoRuleMatchResult, details: array<string, mixed>, fingerprint: ?string}|null
     */
    public function calculate(
        CashTransaction $transaction,
        array $rules,
        CashTransactionAutoRuleApplyMode $mode,
        ?array $pairs = null,
        array $ruleIds = [],
        ?CashTransactionAutoRuleProvenance $source = null,
        ?bool $categoryConfirmed = null,
    ): ?array {
        $skip = $this->matcher->getSkipReason($transaction);
        if (null !== $skip) {
            return ['plan' => null, 'match' => null, 'fingerprint' => null, 'details' => ['reasons' => [$skip->value], 'changes' => []]];
        }
        $match = $this->matcher->match($transaction, $rules);
        if (!$match->hasWinners() && !$match->hasConflict()) {
            return null;
        }
        $source ??= $mode->replacesAutoAssigned() && $match->hasWinners() ? $this->provenance->resolve($transaction) : null;
        $plan = $match->hasWinners() || $this->planner->hasPairConflict($match)
            ? $this->planner->create($match, $transaction, $pairs, $mode, $source, $categoryConfirmed)
            : null;

        $reasons = [];
        if ($match->hasConflict()) {
            $reasons[] = 'conflict';
        }
        if (null !== $plan?->categoryIssue || \in_array($plan?->pairIssue, [CashTransactionAutoRulePairIssue::PROJECT_GROUP, CashTransactionAutoRulePairIssue::UNAVAILABLE, CashTransactionAutoRulePairIssue::INCOMPLETE], true)) {
            $reasons[] = 'unavailable';
        }
        $current = $transaction->getCashflowCategory();
        if (isset($plan->changes['cashflowCategory'])) {
            $reasons[] = match (true) {
                null === $current, in_array($current->getCode(), [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED], true) => 'first_assignment',
                'rule' === $source?->source('cashflowCategory') => 'replace_rule',
                'ai' === $source?->source('cashflowCategory') => 'replace_ai',
                default => 'replace_automatic',
            };
        } elseif (null !== $current && isset($match->winners['cashflowCategory'])
            && $current->getId() !== $match->winners['cashflowCategory']->targetId('cashflowCategory')
            && null === $plan?->categoryIssue) {
            $reasons[] = 'protected';
        }

        $currentProjectId = $transaction->getProjectDirection()?->getId();
        $currentCenterId = $transaction->getResponsibilityCenterId();
        $projectTarget = ($match->winners['projectDirection'] ?? null)?->targetId('projectDirection') ?? $currentProjectId;
        $centerTarget = ($match->winners['responsibilityCenterId'] ?? null)?->targetId('responsibilityCenterId') ?? $currentCenterId;
        $filledPair = null !== $currentProjectId && null !== $currentCenterId;
        if ($filledPair && null === $plan?->pairIssue
            && !isset($plan->changes['projectDirection']) && !isset($plan->changes['responsibilityCenterId'])
            && ($currentProjectId !== $projectTarget || $currentCenterId !== $centerTarget)) {
            $reasons[] = 'protected';
        }

        if (null !== $plan && [] !== $ruleIds) {
            $selected = $plan->restrictToRules($ruleIds);
            $removed = array_diff_key($plan->changes, $selected->changes);
            if ([] !== $removed) {
                $reasons[] = 'other_winner';
            }
            if (isset($removed['cashflowCategory'])) {
                $reasons = array_values(array_diff($reasons, ['first_assignment', 'replace_ai', 'replace_rule', 'replace_automatic']));
            }
            $plan = $selected;
        }

        if (isset($plan->changes['projectDirection']) || isset($plan->changes['responsibilityCenterId'])) {
            $reasons[] = $filledPair && true === $source?->isAutoAssigned('projectDirection') && $source->isAutoAssigned('responsibilityCenterId')
                ? 'replace_rule'
                : 'fill_analytics';
        }
        if (isset($plan->changes['counterparty'])) {
            $reasons[] = 'first_counterparty';
        }
        $reasons = array_values(array_unique($reasons));

        $changes = [];
        $centerNames = array_column($pairs ?? [], 'responsibilityCenterName', 'responsibilityCenterId');
        if (null !== $plan) {
            foreach ($plan->changes as $field => $change) {
                $winner = $plan->rulesByField[$field];
                $changes[$field] = [
                    'before' => match ($field) {
                        'cashflowCategory' => $current?->getName(),
                        'projectDirection' => $transaction->getProjectDirection()?->getName(),
                        'responsibilityCenterId' => $centerNames[$change['before'] ?? ''] ?? $change['before'],
                        'counterparty' => $transaction->getCounterparty()?->getName(),
                        default => $change['before'],
                    },
                    'after' => match ($field) {
                        'cashflowCategory' => $plan->cashflowCategory?->getName(),
                        'projectDirection' => $plan->projectDirection?->getName(),
                        'responsibilityCenterId' => $centerNames[$change['after'] ?? ''] ?? $change['after'],
                        'counterparty' => $plan->counterparty?->getName(),
                        default => $change['after'],
                    },
                    'rule' => $winner->getName(),
                    'rule_id' => $winner->getId(),
                    'revision' => $winner->getRevision(),
                ];
            }
        }
        $conflicts = array_map(
            static fn (CashTransactionAutoRule $rule): array => [$rule->getId(), $rule->getRevision(), $rule->definitionHash()],
            $match->conflicts['cashflowCategory'] ?? [],
        );
        $fingerprint = $plan?->hasChanges()
            ? hash('sha256', $plan->fingerprint($transaction).json_encode([$reasons, $conflicts], \JSON_THROW_ON_ERROR))
            : null;

        return [
            'plan' => $plan,
            'match' => $match,
            'fingerprint' => $fingerprint,
            'details' => [
                'reasons' => $reasons,
                'changes' => $changes,
                'category_issue' => $plan?->categoryIssue,
                'pair_issue' => $plan?->pairIssue?->label(),
            ],
        ];
    }
}
