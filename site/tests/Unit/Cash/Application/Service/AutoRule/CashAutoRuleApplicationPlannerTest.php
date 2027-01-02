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
    public function testRunCountsAutomaticAnalyticsAndKeepsPairTogetherWithRuleFilter(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $category = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build();
        $before = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Первый проект');
        $after = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Другой проект');
        $beforeCenter = Uuid::uuid7()->toString();
        $afterCenter = Uuid::uuid7()->toString();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withCashflowCategory($category)->build()
            ->setProjectDirection($before)->setResponsibilityCenterId($beforeCenter);
        $projectRule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Проект', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $projectRule->setProjectDirection($after);
        $centerRule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'ЦФО', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY, $category);
        $centerRule->setResponsibilityCenterId($afterCenter);
        $resolver = new \App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleProvenanceResolver(
            $this->createStub(\App\Shared\Repository\AuditLogRepository::class), new \Psr\Log\NullLogger(),
        );
        $run = new \App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner(
            new CashAutoRuleMatcher(),
            new CashAutoRuleApplicationPlanner($this->createStub(FinancialResponsibilityCenterFacade::class), new CashCategoryReviewQuery($this->createStub(Connection::class))),
            $resolver,
        );
        $pairs = [new \App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO((string) $after->getId(), $afterCenter)];
        $source = new CashTransactionAutoRuleProvenance(['projectDirection' => true, 'responsibilityCenterId' => true]);
        $mode = CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED;
        $rules = [$projectRule, $centerRule];
        $replacement = $run->calculate($tx, $rules, $mode, $pairs, source: $source);

        self::assertSame(['replace_rule'], $replacement['details']['reasons'] ?? null);
        self::assertSame(['projectDirection', 'responsibilityCenterId'], array_keys($replacement['plan']->changes ?? []));
        $filtered = $run->calculate($tx, $rules, $mode, $pairs, [(string) $projectRule->getId()], $source);
        self::assertSame(['other_winner'], $filtered['details']['reasons'] ?? null);
        self::assertSame([], $filtered['plan']->changes ?? null);
        self::assertNull($filtered['fingerprint'] ?? null);
    }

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

    public function testGroupTargetDoesNotOverrideProtectionOrPreventCompletingCenter(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Выбранный');
        $group = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Группа');
        $center = Uuid::uuid7()->toString();
        $tx = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build()->setProjectDirection($project);
        $rule = new CashTransactionAutoRule(Uuid::uuid7()->toString(), $company, 'Пара', CashTransactionAutoRuleAction::FILL, CashTransactionAutoRuleOperationType::ANY);
        $rule->setProjectDirection($group)->setResponsibilityCenterId($center);
        $pairs = [
            new \App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO((string) $group->getId(), $center, selectable: false),
            new \App\Company\Application\DTO\FinancialResponsibilityCenterProjectDTO((string) $project->getId(), $center),
        ];
        $planner = new CashAutoRuleApplicationPlanner($this->createStub(FinancialResponsibilityCenterFacade::class), new CashCategoryReviewQuery($this->createStub(Connection::class)));
        $match = (new CashAutoRuleMatcher())->match($tx, [$rule]);
        $plan = $planner->create($match, $tx, $pairs);
        self::assertSame(['responsibilityCenterId'], array_keys($plan->changes));
        self::assertNull($plan->pairIssue);

        $tx->setResponsibilityCenterId($center);
        $protected = $planner->create($match, $tx, $pairs);
        self::assertNull($protected->pairIssue);
        self::assertFalse($protected->hasChanges());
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
