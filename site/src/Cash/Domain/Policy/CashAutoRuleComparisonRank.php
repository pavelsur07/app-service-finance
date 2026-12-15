<?php

declare(strict_types=1);

namespace App\Cash\Domain\Policy;

use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;

/** Candidate rank for comparison in preview. Each tier counts independent, distinct requirements. */
final class CashAutoRuleComparisonRank
{
    /** @return list<int> */
    public static function forRule(CashTransactionAutoRule $rule): array
    {
        $rank = [0, 0, 0, 0, 0];
        $required = [];
        $alternatives = [];
        foreach ($rule->getConditions() as $condition) {
            $key = $condition->comparisonKey();
            if (null === $key || Group::EXCLUSION === $condition->getGroup()) {
                continue;
            }
            if (Group::REQUIRED === $condition->getGroup()) {
                if (!isset($required[$key])) {
                    ++$rank[self::tier($condition)];
                }
                $required[$key] = true;
            } else {
                $alternatives[$key] = self::tier($condition);
            }
        }
        if ([] !== $alternatives && [] === array_intersect_key($alternatives, $required)) {
            ++$rank[max($alternatives)];
        }

        return array_values($rank);
    }

    private static function tier(CashTransactionAutoRuleCondition $condition): int
    {
        $field = $condition->getField();
        $operator = $condition->getOperator();

        return match (true) {
            $operator->isNegativeText(), $operator->isValueless() => 4,
            in_array($field, [Field::COUNTERPARTY, Field::MERCHANT_COUNTERPARTY, Field::INN], true) => 0,
            Field::DESCRIPTION === $field && Operator::EQUAL === $operator => 1,
            Field::DESCRIPTION === $field && in_array($operator, [Operator::ANY_PHRASE, Operator::ALL_WORDS, Operator::STARTS_WITH, Operator::ENDS_WITH], true) => 2,
            in_array($field, [Field::DESCRIPTION, Field::COUNTERPARTY_NAME, Field::MERCHANT_NAME, Field::MONEY_ACCOUNT, Field::AMOUNT], true) => 3,
            default => 4,
        };
    }
}
