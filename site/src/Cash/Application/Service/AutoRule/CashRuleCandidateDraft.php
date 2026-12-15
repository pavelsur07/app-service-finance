<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Infrastructure\Query\CashRuleCandidateDismissals;
use App\Cash\Infrastructure\Query\CashRulePhraseQuery;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Company\Facade\CompanyFacade;
use Ramsey\Uuid\Uuid;

final readonly class CashRuleCandidateDraft
{
    public function __construct(
        private CashRuleCandidateCatalog $catalog,
        private CashRulePhraseQuery $phrases,
        private CashRuleCandidateDismissals $dismissals,
        private MoneyAccountRepository $accounts,
        private CompanyFacade $companies,
    ) {
    }

    /** @param list<CashflowCategory> $categories */
    public function fill(CashTransactionAutoRule $rule, string $key, array $categories): bool
    {
        $companyId = (string) $rule->getCompany()->getId();
        $candidate = $this->find($companyId, $key);
        if (null === $candidate || null !== $candidate->sourceRuleId) {
            return false;
        }
        foreach ($categories as $category) {
            if ($category->getId() === $candidate->categoryId) {
                $rule->setCashflowCategory($category);
                $rule->setName(mb_substr($candidate->valueLabel.' → '.$category->getName(), 0, 255));
                $rule->setOperationType($candidate->operationType);
                $counterparty = Field::COUNTERPARTY === $candidate->field ? $this->companies->findCounterpartyByIdAndCompany($candidate->value, $companyId) : null;
                $account = Field::MONEY_ACCOUNT === $candidate->field ? $this->accounts->findOneByIdAndCompanyId($candidate->value, $companyId) : null;
                if ((Field::COUNTERPARTY === $candidate->field && null === $counterparty) || (Field::MONEY_ACCOUNT === $candidate->field && null === $account)) {
                    return false;
                }
                $rule->addCondition(new CashTransactionAutoRuleCondition(
                    field: $candidate->field, operator: Operator::EQUAL,
                    value: null === $counterparty && null === $account ? $candidate->value : null,
                    counterparty: $counterparty, moneyAccount: $account,
                ));
                if (null !== $candidate->evidence || [] !== $candidate->conditions) {
                    $rule->setMode(CashTransactionAutoRuleMode::DISABLED);
                    $rule->setComparisonVersion(CashTransactionAutoRuleComparisonVersion::NORMALIZED);
                }
                foreach ($candidate->conditions as $condition) {
                    $rule->addCondition(new CashTransactionAutoRuleCondition(
                        field: $condition['field'], operator: $condition['operator'],
                        value: $condition['value'], valueTo: $condition['valueTo'] ?? null,
                        group: $condition['group'] ?? Group::REQUIRED,
                    ));
                }
                if (null !== $candidate->phrase) {
                    $rule->addCondition(new CashTransactionAutoRuleCondition(field: Field::DESCRIPTION, operator: Operator::CONTAINS, value: $candidate->phrase));
                }

                return true;
            }
        }

        return false;
    }

    public function addExclusion(CashTransactionAutoRule $rule, string $searchId): bool
    {
        $candidate = Uuid::isValid($searchId) ? $this->find((string) $rule->getCompany()->getId(), $searchId) : null;
        if (null === $candidate || $candidate->sourceRuleId !== $rule->getId() || $candidate->sourceRuleRevision !== $rule->getRevision()) {
            return false;
        }
        foreach ($candidate->conditions as $condition) {
            $rule->addCondition(new CashTransactionAutoRuleCondition(
                field: $condition['field'], operator: $condition['operator'], value: $condition['value'],
                group: $condition['group'] ?? Group::REQUIRED,
            ));
        }

        return true;
    }

    public function find(string $companyId, string $key): ?CashTransactionAutoRuleCandidate
    {
        if (Uuid::isValid($key)) {
            $candidate = $this->phrases->review($companyId, $key)?->candidate;

            return null !== $candidate && !$this->dismissals->has($companyId, $candidate->key()) ? $candidate : null;
        }
        if (1 !== preg_match('/^[0-9a-f]{64}$/D', $key)) {
            return null;
        }

        return $this->catalog->find($companyId, $key);
    }
}
