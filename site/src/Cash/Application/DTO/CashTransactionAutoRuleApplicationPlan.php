<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRulePairIssue;
use App\Company\Entity\Counterparty;
use App\Company\Entity\ProjectDirection;

final readonly class CashTransactionAutoRuleApplicationPlan
{
    /**
     * @param array<string, array{before: ?string, after: ?string}> $changes
     * @param array<string, CashTransactionAutoRule>                $rulesByField
     */
    public function __construct(
        public CashTransactionAutoRule $rule,
        public array $changes,
        public ?CashflowCategory $cashflowCategory,
        public ?ProjectDirection $projectDirection,
        public ?Counterparty $counterparty,
        public array $rulesByField = [],
        public ?string $responsibilityCenterId = null,
        public ?CashTransactionAutoRulePairIssue $pairIssue = null,
        public ?string $categoryIssue = null,
        public ?string $merchantCounterpartyId = null,
    ) {
    }

    public function hasChanges(): bool
    {
        return [] !== $this->changes;
    }

    /** @param list<string> $ruleIds */
    public function restrictToRules(array $ruleIds): self
    {
        if ([] === $ruleIds) {
            return $this;
        }

        $winners = array_filter(
            $this->rulesByField,
            static fn (CashTransactionAutoRule $rule): bool => in_array((string) $rule->getId(), $ruleIds, true),
        );
        if (isset($this->changes['projectDirection'], $this->changes['responsibilityCenterId'])
            && !isset($winners['projectDirection'], $winners['responsibilityCenterId'])) {
            unset($winners['projectDirection'], $winners['responsibilityCenterId']);
        }

        return new self(
            $this->rule, array_intersect_key($this->changes, $winners), $this->cashflowCategory,
            $this->projectDirection, $this->counterparty, $winners, $this->responsibilityCenterId, $this->pairIssue, $this->categoryIssue, $this->merchantCounterpartyId,
        );
    }

    public function fingerprint(CashTransaction $transaction): string
    {
        $rules = array_map(
            static fn (CashTransactionAutoRule $rule): array => [$rule->getId(), $rule->getRevision(), $rule->definitionHash()],
            $this->rulesByField,
        );
        $changes = $this->changes;
        ksort($rules);
        ksort($changes);

        $context = [
            $transaction->getId(), $transaction->getAmount(), $transaction->getCurrency(),
            $transaction->getOccurredAt()->format('Y-m-d'), $transaction->getDirection()->value,
            $transaction->getMoneyAccount()->getId(), $transaction->getDescription(),
            $transaction->getDocType(), $transaction->getImportSource(), $transaction->isTransfer(),
            $transaction->getCashflowCategory()?->getId(), $transaction->getCounterparty()?->getId(),
            $transaction->getProjectDirection()?->getId(), $transaction->getResponsibilityCenterId(),
            $changes, $rules, $this->categoryIssue, $this->pairIssue?->value,
        ];
        $cardPayment = $transaction->getCardPayment();
        if (null !== $cardPayment) {
            ksort($cardPayment);
            $context[] = [$cardPayment, $this->merchantCounterpartyId];
        }

        return hash('sha256', json_encode($context, \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    public function auditDiff(
        string $correlationId,
        CashTransactionAutoRuleApplyMode $mode = CashTransactionAutoRuleApplyMode::SAFE,
    ): array {
        $rulesByField = $this->rulesByField;
        if ([] === $rulesByField) {
            foreach (array_keys($this->changes) as $field) {
                $rulesByField[$field] = $this->rule;
            }
        }

        return [
            'correlationId' => $correlationId,
            'mode' => $mode->value,
            'autoRules' => array_map(
                static fn (CashTransactionAutoRule $rule): array => [
                    'id' => $rule->getId(),
                    'revision' => $rule->getRevision(),
                ],
                $rulesByField,
            ),
            'changes' => $this->changes,
            ...null === $this->merchantCounterpartyId ? [] : ['merchantCounterpartyId' => $this->merchantCounterpartyId],
            'autoRuleDefinitions' => array_map(static fn (CashTransactionAutoRule $rule): array => $rule->explanation(), $rulesByField),
        ];
    }
}
