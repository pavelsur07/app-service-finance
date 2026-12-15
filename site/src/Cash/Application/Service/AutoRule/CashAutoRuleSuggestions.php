<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleSuggestion;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Infrastructure\Query\CashAutoRuleSuggestionDecisions;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;

final readonly class CashAutoRuleSuggestions
{
    public function __construct(
        private CashTransactionAutoRuleRepository $rules,
        private CashAutoRuleSuggestionDecisions $decisions,
        private CashTransactionAutoRuleService $automaticRules,
        private CashAutoRuleMatcher $matcher,
        private CashAutoRuleApplicationPlanner $planner,
        private CashAutoRuleConfirmation $confirmation,
        private CashflowCategoryRepository $categories,
    ) {
    }

    /**
     * @return list<CashAutoRuleSuggestion>
     *
     * @phpstan-impure decisions and rule revisions can change between calls
     */
    public function forTransaction(CashTransaction $transaction, string $actorId): array
    {
        if (null !== $this->automaticRules->getSkipReason($transaction)) {
            return [];
        }

        $rules = $this->rules->findSuggestionsByCompany($transaction->getCompany());
        if ([] === $rules) {
            return [];
        }
        $this->categories->findTreeByCompany($transaction->getCompany());
        $decided = $this->decisions->forTransaction((string) $transaction->getCompany()->getId(), (string) $transaction->getId());
        $suggestions = [];
        foreach ($rules as $rule) {
            if (isset($decided[$rule->getId().':'.$rule->getRevision()])) {
                continue;
            }
            $suggestion = $this->matchingSuggestion($transaction, $rule, $actorId);
            if (null !== $suggestion) {
                $suggestions[] = $suggestion;
            }
        }

        return $suggestions;
    }

    public function forRule(CashTransaction $transaction, CashTransactionAutoRule $rule, string $actorId): ?CashAutoRuleSuggestion
    {
        if (null !== $this->automaticRules->getSkipReason($transaction)) {
            return null;
        }

        return $this->matchingSuggestion($transaction, $rule, $actorId);
    }

    private function matchingSuggestion(CashTransaction $transaction, CashTransactionAutoRule $rule, string $actorId): ?CashAutoRuleSuggestion
    {
        if (CashTransactionAutoRuleMode::SUGGEST !== $rule->getMode() || !$this->matcher->matches($rule, $transaction)) {
            return null;
        }
        $category = $rule->getCashflowCategory();
        if (null === $category) {
            return null;
        }

        $match = new CashTransactionAutoRuleMatchResult(
            $rule,
            matchingRules: [$rule],
            winners: ['cashflowCategory' => $rule],
            merchantCounterpartyId: $rule->hasCardSignals() ? ($this->matcher->merchantEvidence($transaction)['counterparty_id'] ?? null) : null,
        );
        $plan = $this->planner->create($match, $transaction);
        if (!isset($plan->changes['cashflowCategory'])) {
            return null;
        }

        return new CashAutoRuleSuggestion($rule, $category, $this->confirmation->issueApplication($transaction, $actorId, $match, $plan));
    }
}
