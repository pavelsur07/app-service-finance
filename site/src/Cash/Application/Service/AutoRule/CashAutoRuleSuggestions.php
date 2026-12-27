<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleSuggestion;
use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Infrastructure\Query\CashAutoRuleSuggestionDecisions;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;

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
        private CashTransactionRepository $transactions,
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

    /**
     * Статьи, которые предлагают правила для операций очереди. Подписи решения здесь нет:
     * назначение проходит через план пакета.
     *
     * @param list<string> $transactionIds
     *
     * @return array<string, list<array{rule_id: string, rule_name: string, category_id: string, category_name: string}>>
     */
    public function forQueue(Company $company, array $transactionIds): array
    {
        $rules = [] === $transactionIds ? [] : $this->rules->findSuggestionsByCompany($company);
        if ([] === $rules) {
            return [];
        }
        $this->categories->findTreeByCompany($company);
        $companyId = (string) $company->getId();
        $decided = $this->decisions->forCompany($companyId);
        $result = [];
        foreach ($this->transactions->iterateForSuggestions($companyId, $transactionIds) as $transaction) {
            if (null !== $this->matcher->getSkipReason($transaction)) {
                continue;
            }
            $id = (string) $transaction->getId();
            foreach ($rules as $rule) {
                if (isset($decided[$id.':'.$rule->getId().':'.$rule->getRevision()])) {
                    continue;
                }
                $matched = $this->applicable($transaction, $rule);
                if (null !== $matched) {
                    $result[$id][] = ['rule_id' => (string) $rule->getId(), 'rule_name' => $rule->getName(), 'category_id' => (string) $matched[0]->getId(), 'category_name' => $matched[0]->getName()];
                }
            }
        }

        return $result;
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
        $applicable = $this->applicable($transaction, $rule);
        if (null === $applicable) {
            return null;
        }
        [$category, $match, $plan] = $applicable;

        return new CashAutoRuleSuggestion($rule, $category, $this->confirmation->issueApplication($transaction, $actorId, $match, $plan));
    }

    /** @return array{CashflowCategory, CashTransactionAutoRuleMatchResult, CashTransactionAutoRuleApplicationPlan}|null */
    private function applicable(CashTransaction $transaction, CashTransactionAutoRule $rule): ?array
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

        return [$category, $match, $plan];
    }
}
