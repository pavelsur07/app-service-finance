<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;

final class CashAutoRuleDiagnostics
{
    /** @var list<string> */
    public array $contradictions = [];
    /** @var list<CashTransactionAutoRule> */
    public array $equivalent = [];
    /** @var array<string, array{rule: CashTransactionAutoRule, count: int, examples: list<CashTransaction>}> */
    public array $overlaps = [];
    public int $eligible = 0;
    public int $matched = 0;

    /** @param list<CashTransactionAutoRule> $peers */
    public function __construct(?CashTransactionAutoRule $rule = null, array $peers = [])
    {
        if (null === $rule) {
            return;
        }

        $signature = $rule->matchingDefinitionHash();
        foreach ($peers as $peer) {
            if ($peer->getId() !== $rule->getId() && $signature === $peer->matchingDefinitionHash()) {
                $this->equivalent[] = $peer;
            }
        }

        $required = [];
        $excluded = [];
        $exact = [];
        $contradictions = [];
        foreach ($rule->getConditions() as $condition) {
            $key = $condition->comparisonKey();
            if (null === $key) {
                continue;
            }
            $field = $condition->getField();
            if (Group::EXCLUSION === $condition->getGroup()) {
                $excluded[$key] = true;
            } elseif (Group::REQUIRED === $condition->getGroup()) {
                $required[$key] = $field->label();
                if (Operator::EQUAL === $condition->getOperator()
                    && in_array($field, [Field::COUNTERPARTY, Field::MONEY_ACCOUNT, Field::IS_TRANSFER], true)) {
                    if (isset($exact[$field->value]) && $exact[$field->value] !== $key) {
                        $contradictions[] = $field->label();
                    }
                    $exact[$field->value] = $key;
                }
            }
        }
        $this->contradictions = array_values(array_unique([...$contradictions, ...array_values(array_intersect_key($required, $excluded))]));
    }

    /** @param list<CashTransactionAutoRule> $peers */
    public function record(CashTransaction $transaction, CashTransactionAutoRule $rule, array $peers): void
    {
        ++$this->matched;
        foreach ($peers as $peer) {
            if ($peer->getId() === $rule->getId()) {
                continue;
            }
            $id = (string) $peer->getId();
            $this->overlaps[$id] ??= ['rule' => $peer, 'count' => 0, 'examples' => []];
            ++$this->overlaps[$id]['count'];
            if (count($this->overlaps[$id]['examples']) < 5) {
                $this->overlaps[$id]['examples'][] = $transaction;
            }
        }
    }
}
