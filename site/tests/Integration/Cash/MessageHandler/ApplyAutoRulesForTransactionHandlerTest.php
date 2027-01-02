<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\MessageHandler;

use App\Cash\Application\AutoRule\ApplyAutoRuleToTransactionAction;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConflictRecorder;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleProvenanceResolver;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Application\Service\Category\CashflowSystemCategoryService;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Review\CashCategoryReviewItem;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategorySource;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleApplyMode;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Infrastructure\Query\CashAutoRuleQualityQuery;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\MessageHandler\ApplyAutoRulesForTransactionHandler;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

final class ApplyAutoRulesForTransactionHandlerTest extends IntegrationTestCase
{
    public function testDoesNotLoadTransactionOutsideMessageCompany(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $transaction = $this->createTransaction($company, $account);

        foreach ([$user, $company, $account, $transaction] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->expects(self::never())->method('getSkipReason');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Cash auto rules: transaction not found',
                self::callback(static fn (array $context): bool => isset($context['correlationId'])
                    && Uuid::isValid($context['correlationId'])),
            );
        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            $autoRuleService,
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            $logger,
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );

        $handler(new ApplyAutoRulesForTransaction(
            (string) $transaction->getId(),
            '11111111-1111-1111-1111-999999999999',
            new \DateTimeImmutable(),
        ));

        self::assertNull($transaction->getCashflowCategory());
    }

    public function testSkipsDeletedTransactionBeforeMatchingOrFallbackCategory(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $transaction = $this->createTransaction($company, $account);
        $transaction->markDeleted(null);

        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->persist($transaction);
        $this->em->flush();

        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->expects(self::once())
            ->method('getSkipReason')
            ->with($transaction)
            ->willReturn(CashTransactionAutoRuleSkipReason::DELETED);
        $autoRuleService->expects(self::never())->method('match');
        $autoRuleService->expects(self::never())->method('applyMatch');

        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            $autoRuleService,
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );

        $handler(new ApplyAutoRulesForTransaction(
            (string) $transaction->getId(),
            (string) $company->getId(),
            new \DateTimeImmutable(),
        ));

        self::assertNull($transaction->getCashflowCategory());
    }

    public function testAssignsUnallocatedAndReusesSingleSystemCategoryForCompany(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();

        $firstTransaction = $this->createTransaction($company, $account);

        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->persist($firstTransaction);
        $this->em->flush();

        $transactionRepository = self::getContainer()->get(CashTransactionRepository::class);
        $cashflowSystemCategoryService = self::getContainer()->get(CashflowSystemCategoryService::class);

        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->expects(self::exactly(2))
            ->method('match')
            ->willReturn(new CashTransactionAutoRuleMatchResult(null));
        $autoRuleService->expects(self::exactly(2))->method('applyMatch')->willReturn(null);

        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            $transactionRepository,
            $autoRuleService,
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            $cashflowSystemCategoryService,
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );

        $quality = self::getContainer()->get(CashAutoRuleQualityQuery::class);
        self::assertNull($quality->observedSince((string) $company->getId()));
        $handler(new ApplyAutoRulesForTransaction(
            $firstTransaction->getId() ?? '',
            $company->getId() ?? '',
            new \DateTimeImmutable('2024-01-01T00:00:00+00:00'),
        ));

        $firstObservation = $quality->observedSince((string) $company->getId());
        self::assertNotNull($firstObservation);
        self::assertNull($quality->observedSince(Uuid::uuid7()->toString()));
        $firstReloaded = $transactionRepository->find($firstTransaction->getId());
        self::assertInstanceOf(CashTransaction::class, $firstReloaded);
        self::assertNotNull($firstReloaded->getCashflowCategory());
        self::assertSame(CashflowCategory::CODE_UNALLOCATED, $firstReloaded->getCashflowCategory()?->getCode());
        self::assertSame('Не распределено', $firstReloaded->getCashflowCategory()?->getName());

        $reloadedCompany = $this->em->find(Company::class, $company->getId());
        $reloadedAccount = $this->em->find(MoneyAccount::class, $account->getId());
        self::assertInstanceOf(Company::class, $reloadedCompany);
        self::assertInstanceOf(MoneyAccount::class, $reloadedAccount);

        $secondTransaction = $this->createTransaction($reloadedCompany, $reloadedAccount);
        $this->em->persist($secondTransaction);
        $this->em->flush();

        $handler(new ApplyAutoRulesForTransaction(
            $secondTransaction->getId() ?? '',
            $company->getId() ?? '',
            new \DateTimeImmutable('2024-01-01T00:01:00+00:00'),
        ));

        self::assertEquals($firstObservation, $quality->observedSince((string) $company->getId()));
        $secondReloaded = $transactionRepository->find($secondTransaction->getId());
        self::assertInstanceOf(CashTransaction::class, $secondReloaded);

        $firstCategoryId = $firstReloaded->getCashflowCategory()?->getId();
        $secondCategoryId = $secondReloaded->getCashflowCategory()?->getId();

        self::assertNotNull($secondCategoryId);
        self::assertSame($firstCategoryId, $secondCategoryId);

        $categoryCount = (int) $this->em->getRepository(CashflowCategory::class)->count([
            'company' => $company,
            'systemCode' => CashflowCategory::CODE_UNALLOCATED,
        ]);
        self::assertSame(1, $categoryCount);
    }

    public function testReclassifiesUnallocatedTransactionWithFillRule(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $unallocated = (new CashflowCategory(Uuid::uuid4()->toString(), $company))
            ->setName('Не распределено')
            ->markAsSystem(CashflowCategory::CODE_UNALLOCATED);
        $targetCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))
            ->setName('Аренда');
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Аренда',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $targetCategory,
        );
        $transaction = $this->createTransaction($company, $account)
            ->setCashflowCategory($unallocated);

        $this->em->persist($user);
        $this->em->persist($company);
        $this->em->persist($account);
        $this->em->persist($unallocated);
        $this->em->persist($targetCategory);
        $this->em->persist($rule);
        $this->em->persist($transaction);
        $this->em->flush();

        $loggedCorrelationIds = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(
            static function (string $message, array $context) use (&$loggedCorrelationIds): void {
                if ('Cash auto rules applied' === $message) {
                    $loggedCorrelationIds[] = $context['correlationId'] ?? null;
                }
            },
        );
        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            self::getContainer()->get(CashTransactionAutoRuleService::class),
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            $logger,
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );
        $correlationId = Uuid::uuid7()->toString();

        $message = new ApplyAutoRulesForTransaction(
            $transaction->getId() ?? '',
            $company->getId() ?? '',
            new \DateTimeImmutable('2024-01-01T00:00:00+00:00'),
            $correlationId,
        );
        $handler($message);
        $handler($message);

        $reloaded = $this->em->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $reloaded);
        self::assertSame($targetCategory->getId(), $reloaded->getCashflowCategory()?->getId());

        $applicationAuditLogs = array_filter(
            $this->em->getRepository(AuditLog::class)->findBy(['entityId' => $transaction->getId()]),
            static fn (AuditLog $auditLog): bool => $rule->getId()
                === ($auditLog->getDiff()['autoRules']['cashflowCategory']['id'] ?? null),
        );
        self::assertCount(1, $applicationAuditLogs);
        $applicationAuditLog = reset($applicationAuditLogs);
        self::assertInstanceOf(AuditLog::class, $applicationAuditLog);
        self::assertSame([$correlationId, $correlationId], $loggedCorrelationIds);
        self::assertSame([
            'correlationId' => $correlationId,
            'mode' => CashTransactionAutoRuleApplyMode::SAFE->value,
            'autoRules' => [
                'cashflowCategory' => [
                    'id' => $rule->getId(),
                    'revision' => 1,
                ],
            ],
            'changes' => [
                'cashflowCategory' => [
                    'before' => $unallocated->getId(),
                    'after' => $targetCategory->getId(),
                ],
            ],
        ], array_diff_key($applicationAuditLog->getDiff() ?? [], ['autoRuleDefinitions' => true]));
    }

    public function testConflictAndIncompletePairDoNotApplyProjectAlone(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $firstCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Аренда');
        $secondCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Комиссия');
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Project');
        $firstRule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Аренда',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $firstCategory,
        );
        $firstRule->setProjectDirection($project);
        $secondRule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Комиссия',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $secondCategory,
        );
        $secondRule->setProjectDirection($project);
        $transaction = $this->createTransaction($company, $account);

        foreach ([$user, $company, $account, $firstCategory, $secondCategory, $project, $firstRule, $secondRule, $transaction] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $manual = self::getContainer()->get(ApplyAutoRuleToTransactionAction::class);
        $manual((string) $company->getId(), (string) $transaction->getId(), '');
        self::assertSame(2, (int) $this->connection->fetchOne(
            'SELECT count(*) FROM cash_auto_rule_category_conflict WHERE company_id = ? AND transaction_id = ?',
            [$company->getId(), $transaction->getId()],
        ));

        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            self::getContainer()->get(CashTransactionAutoRuleService::class),
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );

        $handler(new ApplyAutoRulesForTransaction(
            $transaction->getId() ?? '',
            $company->getId() ?? '',
            new \DateTimeImmutable('2024-01-01T00:00:00+00:00'),
        ));

        $reloaded = $this->em->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $reloaded);
        self::assertSame(CashflowCategory::CODE_UNALLOCATED, $reloaded->getCashflowCategory()?->getCode());
        self::assertNull($reloaded->getProjectDirection());
        self::assertNull($reloaded->getResponsibilityCenterId());

        $handler(new ApplyAutoRulesForTransaction((string) $transaction->getId(), (string) $company->getId(), new \DateTimeImmutable()));
        $rows = $this->connection->fetchFirstColumn(
            'SELECT rule_id FROM cash_auto_rule_category_conflict WHERE company_id = ? AND transaction_id = ? AND revision = 1 ORDER BY rule_id',
            [$company->getId(), $transaction->getId()],
        );
        self::assertEqualsCanonicalizing([$firstRule->getId(), $secondRule->getId()], $rows);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['worker'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['manual'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['general'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['leaf'])]
    public function testAllocationAutoRulePair(string $case): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $category = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Аренда');
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Краснодар — продажи', 'general' === $case ? ProjectDirection::CODE_GENERAL : null);
        $center = new FinancialResponsibilityCenter(
            (string) $company->getId(),
            'CFO_KRASNODAR',
            'Краснодар',
        );
        $pair = new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center);
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Продажи Краснодар',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $category,
        );
        $rule->setProjectDirection($project)->setResponsibilityCenterId($center->getId());
        $transaction = $this->createTransaction($company, $account)->setCashflowCategory($category);

        foreach ([$user, $company, $account, $category, $project, $center, $pair, $rule, $transaction] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        if ('leaf' !== $case) {
            $this->em->persist((new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project));
            $this->em->flush();
        }
        if ('manual' === $case) {
            $result = self::getContainer()->get(ApplyAutoRuleToTransactionAction::class)((string) $company->getId(), (string) $transaction->getId(), (string) $rule->getId());
            self::assertNotNull($result);
            self::assertFalse($result['changed'] ?? null);
            self::assertIsString($result['message'] ?? null);
            self::assertStringContainsString('групп', $result['message']);

            return;
        }

        $issues = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(static function (string $message, array $context) use (&$issues): void {
            $issues[] = $context['pairIssue'] ?? null;
        });
        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            self::getContainer()->get(CashTransactionAutoRuleService::class),
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            $logger,
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );
        $correlationId = Uuid::uuid7()->toString();

        $message = new ApplyAutoRulesForTransaction(
            (string) $transaction->getId(),
            (string) $company->getId(),
            new \DateTimeImmutable('2024-01-01T00:00:00+00:00'),
            $correlationId,
        );
        $handler($message);
        $handler($message);

        $reloaded = $this->em->find(CashTransaction::class, $transaction->getId());
        self::assertInstanceOf(CashTransaction::class, $reloaded);
        if ('worker' === $case) {
            self::assertContains('PROJECT_GROUP', $issues);
            self::assertNull($reloaded->getProjectDirection());
            self::assertNull($reloaded->getResponsibilityCenterId());

            return;
        }
        self::assertSame($project->getId(), $reloaded->getProjectDirection()?->getId());
        self::assertSame($center->getId(), $reloaded->getResponsibilityCenterId());

        $applicationAudits = array_values(array_filter(
            $this->em->getRepository(AuditLog::class)->findBy(['entityId' => $transaction->getId()]),
            static fn (AuditLog $audit): bool => isset($audit->getDiff()['autoRules']['responsibilityCenterId']),
        ));
        self::assertCount(1, $applicationAudits);
        self::assertSame([
            'correlationId' => $correlationId,
            'mode' => CashTransactionAutoRuleApplyMode::SAFE->value,
            'autoRules' => [
                'projectDirection' => ['id' => $rule->getId(), 'revision' => 1],
                'responsibilityCenterId' => ['id' => $rule->getId(), 'revision' => 1],
            ],
            'changes' => [
                'projectDirection' => ['before' => null, 'after' => $project->getId()],
                'responsibilityCenterId' => ['before' => null, 'after' => $center->getId()],
            ],
        ], array_diff_key($applicationAudits[0]->getDiff() ?? [], ['autoRuleDefinitions' => true]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function assignments(): iterable
    {
        yield 'rule' => ['autoRules', false];
        yield 'confirmed rule' => ['autoRules', true];
        yield 'confirmed AI' => ['aiSuggestion', true];
    }

    #[DataProvider('assignments')]
    public function testUnsafeModeReplacesAutoAssignedCategoryAndKeepsActorInAudit(string $source, bool $confirmed): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $oldCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Старая');
        $newCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Новая');
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Новое правило',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $newCategory,
        );
        $transaction = $this->createTransaction($company, $account)->setCashflowCategory($oldCategory);

        foreach ([$user, $company, $account, $oldCategory, $newCategory, $rule, $transaction] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->em->persist(new AuditLog(
            (string) $company->getId(),
            CashTransaction::class,
            (string) $transaction->getId(),
            AuditLogAction::UPDATE,
            [
                $source => [
                    'cashflowCategory' => ['id' => Uuid::uuid4()->toString(), 'revision' => 1],
                ],
                'changes' => [
                    'cashflowCategory' => ['before' => null, 'after' => $oldCategory->getId()],
                ],
            ],
            createdAt: new \DateTimeImmutable('+1 minute'),
        ));
        $this->em->flush();

        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            self::getContainer()->get(CashTransactionAutoRuleService::class),
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );
        if ($confirmed) {
            $item = new CashCategoryReviewItem(
                (string) $company->getId(), (string) $transaction->getId(), CashCategoryReviewItemKind::SAMPLE, [],
                'autoRules' === $source ? CashCategorySource::RULE : CashCategorySource::AI_AUTO,
                $oldCategory->getId(), $oldCategory->getId(), false, (string) $user->getId(), new \DateTimeImmutable('+2 minutes'),
            );
            $this->em->persist($item);
            // Первая синхронизация разбивки после правки описания не меняет статью.
            $this->em->persist(new AuditLog(
                (string) $company->getId(), CashTransaction::class, (string) $transaction->getId(), AuditLogAction::UPDATE,
                ['splits' => [[], [['category' => $oldCategory->getId(), 'amount' => $transaction->getAmount()]]]],
                createdAt: new \DateTimeImmutable('+3 minutes'),
            ));
            $this->em->flush();
            $handler(new ApplyAutoRulesForTransaction(
                (string) $transaction->getId(), (string) $company->getId(), new \DateTimeImmutable(),
                mode: CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED, initiatedByUserId: (string) $user->getId(),
            ));
            $current = $this->em->find(CashTransaction::class, $transaction->getId());
            self::assertSame($oldCategory->getId(), $current?->getCashflowCategory()?->getId());
            $confirmation = $this->em->find(CashCategoryReviewItem::class, $item->getId());
            self::assertNotNull($confirmation);
            $this->em->remove($confirmation);
            $this->em->flush();
            $this->em->clear();
        }
        $handler(new ApplyAutoRulesForTransaction(
            (string) $transaction->getId(),
            (string) $company->getId(),
            new \DateTimeImmutable(),
            Uuid::uuid7()->toString(),
            CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED,
            (string) $user->getId(),
        ));

        $reloaded = $this->em->find(CashTransaction::class, $transaction->getId());
        self::assertSame($newCategory->getId(), $reloaded?->getCashflowCategory()?->getId());
        $replacementAudits = array_values(array_filter(
            $this->em->getRepository(AuditLog::class)->findBy(['entityId' => $transaction->getId()]),
            static fn (AuditLog $audit): bool => $newCategory->getId()
                === ($audit->getDiff()['changes']['cashflowCategory']['after'] ?? null),
        ));
        self::assertCount(1, $replacementAudits);
        self::assertSame($user->getId(), $replacementAudits[0]->getActorUserId());
    }

    public function testUnsafeModePreservesCategoryAfterManualChange(): void
    {
        $user = UserBuilder::aUser()->withIndex(1)->build();
        $company = CompanyBuilder::aCompany()->withIndex(1)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $autoCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Авто');
        $manualCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Ручная');
        $targetCategory = (new CashflowCategory(Uuid::uuid4()->toString(), $company))->setName('Новая');
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Изменённое правило',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $targetCategory,
        );
        $transaction = $this->createTransaction($company, $account)->setCashflowCategory($manualCategory);

        foreach ([$user, $company, $account, $autoCategory, $manualCategory, $targetCategory, $rule, $transaction] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();
        $this->em->persist(new AuditLog(
            (string) $company->getId(),
            CashTransaction::class,
            (string) $transaction->getId(),
            AuditLogAction::UPDATE,
            [
                'autoRules' => [
                    'cashflowCategory' => ['id' => Uuid::uuid4()->toString(), 'revision' => 1],
                ],
                'changes' => [
                    'cashflowCategory' => ['before' => null, 'after' => $autoCategory->getId()],
                ],
            ],
            createdAt: new \DateTimeImmutable('2030-01-01 10:00:00'),
        ));
        $this->em->persist(new AuditLog(
            (string) $company->getId(),
            CashTransaction::class,
            (string) $transaction->getId(),
            AuditLogAction::UPDATE,
            ['cashflowCategory' => [$autoCategory->getId(), $manualCategory->getId()]],
            (string) $user->getId(),
            new \DateTimeImmutable('2030-01-01 10:01:00'),
        ));
        $this->em->flush();

        $handler = new ApplyAutoRulesForTransactionHandler(
            $this->em,
            self::getContainer()->get(CashTransactionRepository::class),
            self::getContainer()->get(CashTransactionAutoRuleService::class),
            self::getContainer()->get(CashTransactionSplitSynchronizer::class),
            self::getContainer()->get(CashflowSystemCategoryService::class),
            self::getContainer()->get(AutoRuleDispatchGuard::class),
            self::getContainer()->get(CashTransactionAutoRuleProvenanceResolver::class),
            new NullLogger(),
            self::getContainer()->get(CashAutoRuleConflictRecorder::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAutoRuleRunStore::class),
            self::getContainer()->get(\App\Cash\Application\Service\AutoRule\CashAutoRuleRunPlanner::class),
            self::getContainer()->get(\App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository::class),
            self::getContainer()->get(CashAutoRuleCommitBarrier::class),
            self::getContainer()->get(\App\Cash\Infrastructure\Query\CashAssignmentBatchStore::class),
        );
        $handler(new ApplyAutoRulesForTransaction(
            (string) $transaction->getId(),
            (string) $company->getId(),
            new \DateTimeImmutable(),
            Uuid::uuid7()->toString(),
            CashTransactionAutoRuleApplyMode::REPLACE_AUTO_ASSIGNED,
            (string) $user->getId(),
        ));

        $reloaded = $this->em->find(CashTransaction::class, $transaction->getId());
        self::assertSame($manualCategory->getId(), $reloaded?->getCashflowCategory()?->getId());
        $replacementAudits = array_filter(
            $this->em->getRepository(AuditLog::class)->findBy(['entityId' => $transaction->getId()]),
            static fn (AuditLog $audit): bool => $targetCategory->getId()
                === ($audit->getDiff()['changes']['cashflowCategory']['after'] ?? null),
        );
        self::assertCount(0, $replacementAudits);
    }

    private function createTransaction(Company $company, MoneyAccount $account): CashTransaction
    {
        return new CashTransaction(
            Uuid::uuid4()->toString(),
            $company,
            $account,
            CashDirection::OUTFLOW,
            '100.00',
            'RUB',
            new \DateTimeImmutable('2024-01-02'),
        );
    }
}
