<?php

declare(strict_types=1);

namespace App\Cash\Application\Service\AutoRule;

use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Application\DTO\CashRulePhraseTarget;
use App\Cash\Application\DTO\CashRulePhraseWindow;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleComparisonVersion;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionGroup as Group;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;

final readonly class CashRulePhraseRefinement
{
    public function __construct(private CashTransactionAutoRuleRepository $rules, private CashAutoRuleQualityQuery $quality)
    {
    }

    /** The comparison sample models the rule's full positive condition and direction. */
    public static function target(CashTransactionAutoRule $rule): ?CashRulePhraseTarget
    {
        $base = $rule->getConditions()->first();
        $category = $rule->getCashflowCategory();
        if (!$rule->isActive() || CashTransactionAutoRuleOperationType::ANY === $rule->getOperationType()
            || CashTransactionAutoRuleComparisonVersion::NORMALIZED !== $rule->getComparisonVersion()
            || 1 !== $rule->getConditions()->count() || !$base instanceof CashTransactionAutoRuleCondition
            || Field::COUNTERPARTY !== $base->getField() || Operator::EQUAL !== $base->getOperator()
            || Group::REQUIRED !== $base->getGroup() || null === $base->getCounterparty() || null === $category) {
            return null;
        }

        return CashRulePhraseTarget::fromRow([
            'counterparty_id' => $base->getCounterparty()->getId(), 'counterparty_name' => $base->getCounterparty()->getName(),
            'category_id' => $category->getId(), 'category_name' => $category->getName(),
            'direction' => $rule->getOperationType()->value, 'rule_id' => $rule->getId(),
            'rule_revision' => $rule->getRevision(), 'rule_name' => $rule->getName(),
        ]);
    }

    public function resolve(string $companyId, string $ruleId, ?int $revision = null): ?CashRulePhraseTarget
    {
        $rule = $this->rules->findOneByIdAndCompanyId($ruleId, $companyId);

        return null !== $rule && (null === $revision || $revision === $rule->getRevision()) ? self::target($rule) : null;
    }

    /** @return list<string> */
    public function corrections(string $companyId, string $ruleId, int $revision, CashRulePhraseWindow $window): array
    {
        return $this->quality->correctedTransactionIds(
            $companyId, $ruleId, $revision, CashAutoRuleQualityPeriod::fromStrings($window->trainingFrom, $window->checkingTo),
        );
    }
}
