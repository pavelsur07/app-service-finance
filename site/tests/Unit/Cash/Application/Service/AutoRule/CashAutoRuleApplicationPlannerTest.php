<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application\Service\AutoRule;

use App\Cash\Api\Response\CashAutoRulePreviewResponse;
use App\Cash\Application\DTO\CashTransactionAutoRuleProvenance;
use App\Cash\Application\Service\AutoRule\CashAutoRuleApplicationPlanner;
use App\Cash\Application\Service\AutoRule\CashAutoRuleMatcher;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField as Field;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionOperator as Operator;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionAutoRulePairIssue;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Company\Entity\ProjectDirection;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class CashAutoRuleApplicationPlannerTest extends TestCase
{
    public function testOnlyExplicitDirectionAllowsReversalAgainstInheritedFlow(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withDirection(CashDirection::INFLOW)->withAmount('1990.00')->build()->setDescription('Сторно HOSTKEY');
        $parent = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withIndex(1)->build()->setOperationType(PaymentPlanType::OUTFLOW);
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build()->setParent($parent);
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Возврат', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category, $party);
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: Field::DESCRIPTION, operator: Operator::CONTAINS, value: 'HOSTKEY'));
        $rule->addCondition(new CashTransactionAutoRuleCondition(field: Field::AMOUNT, operator: Operator::EQUAL, value: '1 990,00'));
        $planner = new CashAutoRuleApplicationPlanner($this->createStub(FinancialResponsibilityCenterFacade::class), new CashCategoryReviewQuery($this->createStub(Connection::class)));
        $matcher = new CashAutoRuleMatcher();
        $plan = $planner->create($matcher->match($transaction, [$rule]), $transaction);
        self::assertSame(['counterparty'], array_keys($plan->changes));
        self::assertNotNull($plan->categoryIssue);
        $preview = CashAutoRulePreviewResponse::fromPreview(['transaction' => $transaction, 'rule' => $rule, 'plan' => $plan])->toArray();
        self::assertSame($plan->categoryIssue, $preview['message']);

        $rule->setOperationType(CashTransactionAutoRuleOperationType::INFLOW);
        $plan = $planner->create($matcher->match($transaction, [$rule]), $transaction);
        self::assertSame($category->getId(), $plan->changes['cashflowCategory']['after']);
        self::assertNull($plan->categoryIssue);
        $transaction->setDirection(CashDirection::OUTFLOW);
        self::assertFalse($matcher->match($transaction, [$rule])->hasWinners());
        $rule->setOperationType(CashTransactionAutoRuleOperationType::ANY);
        self::assertArrayHasKey('cashflowCategory', $planner->create($matcher->match($transaction, [$rule]), $transaction)->changes);
    }

    public function testUnavailableWinnerDoesNotFallBackToLowerPriority(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $other = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withIndex(1)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Основное', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::OUTFLOW, $category);
        $fallback = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Общее', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $other);
        $planner = new CashAutoRuleApplicationPlanner($this->createStub(FinancialResponsibilityCenterFacade::class), new CashCategoryReviewQuery($this->createStub(Connection::class)));
        $match = (new CashAutoRuleMatcher())->match($tx, [$fallback, $rule]);
        $category->setStatus(CashflowCategoryStatus::DISABLED);
        self::assertFalse($planner->create($match, $tx)->hasChanges());
        $tx->setCashflowCategory($other);
        self::assertNull($planner->create($match, $tx)->categoryIssue, 'При ручной статье SAFE не пытается менять категорию.');
        $tx->setCashflowCategory(null);
        $category->setStatus(CashflowCategoryStatus::ACTIVE);
        $other->setParent($category);
        self::assertFalse($planner->create($match, $tx)->hasChanges());
        $other->setParent(null);
        $category->markAsSystem(\App\Cash\Entity\Transaction\CashflowCategory::CODE_TECHNICAL_OUT);
        self::assertFalse($planner->create($match, $tx)->hasChanges());
    }

    public function testExplicitEmptyPairSnapshotDoesNotReloadUnavailablePairOrMutate(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Project');
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Pair', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        $rule->setProjectDirection($project)->setResponsibilityCenterId(Uuid::uuid4()->toString());
        $facade = $this->createMock(FinancialResponsibilityCenterFacade::class);
        $facade->expects(self::never())->method('getActivePairs');
        $planner = new CashAutoRuleApplicationPlanner($facade, new CashCategoryReviewQuery($this->createStub(Connection::class)));
        $match = (new CashAutoRuleMatcher())->match($transaction, [$rule]);

        $plan = $planner->create($match, $transaction, []);

        self::assertTrue($planner->requiresPairSnapshot([$rule]));
        self::assertFalse($planner->requiresPairSnapshot([]));
        self::assertSame(CashTransactionAutoRulePairIssue::UNAVAILABLE, $plan->pairIssue);
        self::assertFalse($plan->hasChanges());
        self::assertNull($transaction->getProjectDirection());
        self::assertNull($transaction->getResponsibilityCenterId());
    }

    public function testProvenanceOnlyAllowsReplacementInReplaceModeWithoutMutation(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $current = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $target = CashflowCategoryBuilder::aCashflowCategory()->withId(Uuid::uuid4()->toString())->withCompany($company)->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withCashflowCategory($current)->build();
        $rule = new CashTransactionAutoRule(Uuid::uuid4()->toString(), $company, 'Category', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $target);
        $facade = $this->createMock(FinancialResponsibilityCenterFacade::class);
        $facade->expects(self::never())->method('getActivePairs');
        $planner = new CashAutoRuleApplicationPlanner($facade, new CashCategoryReviewQuery($this->createStub(Connection::class)));
        $match = (new CashAutoRuleMatcher())->match($transaction, [$rule]);
        $provenance = new CashTransactionAutoRuleProvenance(['cashflowCategory' => true]);

        self::assertFalse($planner->create($match, $transaction, provenance: $provenance)->hasChanges());
        self::assertFalse($planner->create($match, $transaction, mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED)->hasChanges());
        $replace = $planner->create($match, $transaction, mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED, provenance: $provenance);
        self::assertSame(['cashflowCategory' => ['before' => $current->getId(), 'after' => $target->getId()]], $replace->changes);
        self::assertSame($rule, $replace->rulesByField['cashflowCategory']);
        self::assertSame($current, $transaction->getCashflowCategory());
    }
}
