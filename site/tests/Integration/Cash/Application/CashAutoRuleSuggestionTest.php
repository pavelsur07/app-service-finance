<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\AutoRule\DecideCashAutoRuleSuggestionAction;
use App\Cash\Application\Service\AutoRule\CashAutoRuleSuggestions;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Transaction\CashCategorySuggestionDecisionOutcome as Outcome;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Ramsey\Uuid\Uuid;

final class CashAutoRuleSuggestionTest extends PostgresResetTestCase
{
    public function testHostkeyRefundCanBeAcceptedOnceAsAManualAssignment(): void
    {
        [$transaction, $rule, $automatic, $actorId] = $this->fixture();
        $companyId = (string) $transaction->getCompany()->getId();
        $transactionId = (string) $transaction->getId();
        $ruleId = (string) $rule->getId();
        $suggestions = self::getContainer()->get(CashAutoRuleSuggestions::class);
        $decide = self::getContainer()->get(DecideCashAutoRuleSuggestionAction::class);
        $automaticRules = self::getContainer()->get(CashTransactionAutoRuleService::class);

        self::assertSame($automatic, $automaticRules->match($transaction)->rule);
        $shown = $suggestions->forTransaction($transaction, $actorId);
        self::assertCount(1, $shown);
        self::assertSame($rule, $shown[0]->rule);
        $acceptedCategoryId = $shown[0]->category->getId();
        self::assertNull($transaction->getCashflowCategory());

        foreach ([1, 2] as $attempt) {
            self::assertSame(Outcome::ACCEPTED, $decide($companyId, $transactionId, $ruleId, $rule->getRevision(), $actorId, $shown[0]->token, true)->outcome, (string) $attempt);
        }
        $assigned = $this->em->find(CashTransaction::class, $transactionId);
        self::assertInstanceOf(CashTransaction::class, $assigned);
        self::assertSame($acceptedCategoryId, $assigned->getCashflowCategory()?->getId());
        $split = $transaction->getSplits()->first();
        self::assertInstanceOf(CashTransactionSplit::class, $split);
        self::assertSame(CashTransactionSplitSource::MANUAL, $split->getSource());
        self::assertSame([], $suggestions->forTransaction($transaction, $actorId));
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT count(*) FROM cash_auto_rule_suggestion_decision WHERE company_id = ? AND transaction_id = ?',
            [$companyId, $transactionId],
        ));

        $worker = self::getContainer()->get(ApplyAutoRulesForTransactionHandler::class);
        $worker(new ApplyAutoRulesForTransaction(
            $transactionId, $companyId, new \DateTimeImmutable(),
            mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED, initiatedByUserId: $actorId,
        ));
        self::assertSame($acceptedCategoryId, $this->em->find(CashTransaction::class, $transactionId)?->getCashflowCategory()?->getId());
    }

    public function testChangedOperationInvalidatesDecisionAndDismissalIsScopedToRevision(): void
    {
        [$transaction, $rule, , $actorId] = $this->fixture();
        $companyId = (string) $transaction->getCompany()->getId();
        $transactionId = (string) $transaction->getId();
        $ruleId = (string) $rule->getId();
        $suggestions = self::getContainer()->get(CashAutoRuleSuggestions::class);
        $decide = self::getContainer()->get(DecideCashAutoRuleSuggestionAction::class);
        $shown = $suggestions->forTransaction($transaction, $actorId);
        $transaction->setAmount('2000.00');
        $this->em->flush();

        $stale = $decide($companyId, $transactionId, $ruleId, $rule->getRevision(), $actorId, $shown[0]->token, true);
        self::assertSame(Outcome::STALE, $stale->outcome);
        self::assertStringContainsString('Данные операции', (string) $stale->message);
        $fresh = $suggestions->forTransaction($transaction, $actorId);
        self::assertSame(Outcome::DISMISSED, $decide($companyId, $transactionId, $ruleId, $rule->getRevision(), $actorId, $fresh[0]->token, false)->outcome);
        self::assertSame([], $suggestions->forTransaction($transaction, $actorId));
        self::assertNull($transaction->getCashflowCategory());

        $rule->setPriority($rule->getPriority() + 1);
        $this->em->flush();
        self::assertCount(1, $suggestions->forTransaction($transaction, $actorId));
    }

    public function testForeignCompanyAndNewLockCannotAcceptOffer(): void
    {
        [$transaction, $rule, , $actorId] = $this->fixture();
        $company = $transaction->getCompany();
        $companyId = (string) $company->getId();
        $transactionId = (string) $transaction->getId();
        $ruleId = (string) $rule->getId();
        $suggestions = self::getContainer()->get(CashAutoRuleSuggestions::class);
        $decide = self::getContainer()->get(DecideCashAutoRuleSuggestionAction::class);
        $shown = $suggestions->forTransaction($transaction, $actorId);
        self::assertSame(Outcome::STALE, $decide(Uuid::uuid7()->toString(), $transactionId, $ruleId, $rule->getRevision(), $actorId, $shown[0]->token, true)->outcome);

        $company->setFinanceLockBefore($transaction->getOccurredAt()->modify('+1 day'));
        $this->em->flush();
        self::assertSame(Outcome::STALE, $decide($companyId, $transactionId, $ruleId, $rule->getRevision(), $actorId, $shown[0]->token, true)->outcome);
        self::assertNull($transaction->getCashflowCategory());
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT count(*) FROM cash_auto_rule_suggestion_decision WHERE company_id = ? AND transaction_id = ?',
            [$companyId, $transactionId],
        ));
    }

    public function testLegacyUpdateKeepsSuggestionOutOfAutomaticRules(): void
    {
        [$transaction, $rule, $automatic] = $this->fixture();
        $connection = $this->em->getConnection();
        $connection->executeStatement(
            'UPDATE cash_transaction_auto_rule SET is_active = TRUE, name = ? WHERE company_id = ? AND id = ?',
            ['Правка прежней версией', $transaction->getCompany()->getId(), $rule->getId()],
        );
        $this->em->refresh($rule);
        self::assertSame(CashTransactionAutoRuleMode::SUGGEST, $rule->getMode());
        self::assertSame('Правка прежней версией', $rule->getName());
        self::assertSame($automatic, self::getContainer()->get(CashTransactionAutoRuleService::class)->match($transaction)->rule);
    }

    /** @return array{CashTransaction, CashTransactionAutoRule, CashTransactionAutoRule, string} */
    private function fixture(): array
    {
        $owner = UserBuilder::aUser()->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $expense = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withId(Uuid::uuid7()->toString())->withName('Хостинг')->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withId(Uuid::uuid7()->toString())->withName('Прочее')->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Возврат HOSTKEY', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::INFLOW, $expense);
        $rule->setMode(CashTransactionAutoRuleMode::SUGGEST);
        $automatic = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Другой приток', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::INFLOW, $other);
        foreach ([$rule, $automatic] as $item) {
            $item->addCondition(new CashTransactionAutoRuleCondition(field: CashTransactionAutoRuleConditionField::DESCRIPTION, operator: CashTransactionAutoRuleConditionOperator::CONTAINS, value: 'HOSTKEY'));
        }

        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withDirection(CashDirection::INFLOW)->withAmount('1990.00')->build()->setDescription('Возврат HOSTKEY');
        foreach ([$owner, $company, $account, $expense, $other, $rule, $automatic, $transaction] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [$transaction, $rule, $automatic, (string) $owner->getId()];
    }
}
