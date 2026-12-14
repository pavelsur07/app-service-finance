<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application\AutoRule;

use App\Cash\Application\AutoRule\ApplyAutoRuleToTransactionAction;
use App\Cash\Application\DTO\CashTransactionAutoRuleApplicationPlan;
use App\Cash\Application\DTO\CashTransactionAutoRuleMatchResult;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConfirmation;
use App\Cash\Application\Service\AutoRule\CashAutoRuleConflictRecorder;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleProvenanceResolver;
use App\Cash\Application\Service\AutoRule\CashTransactionAutoRuleService;
use App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleSkipReason;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Entity\AuditLog;
use App\Shared\Repository\AuditLogRepository;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;

/**
 * Ручное применение автоправила к одной операции (окно «Автоправило» острова «Операции ДДС»).
 */
final class ApplyAutoRuleToTransactionActionTest extends TestCase
{
    public function testManualApplyRejectsRuleIdThatIsNotTheCurrentWinner(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $winner = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Winner',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build(),
        );

        $transactionRepository = $this->createMock(CashTransactionRepository::class);
        $transactionRepository->method('findOneByIdAndCompanyIdForUpdate')
            ->with($transaction->getId(), $company->getId())
            ->willReturn($transaction);
        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->method('getSkipReason')->with($transaction)->willReturn(null);
        $autoRuleService->method('match')->with($transaction)->willReturn(new CashTransactionAutoRuleMatchResult(
            $winner,
            winners: ['cashflowCategory' => $winner],
        ));
        $autoRuleService->expects(self::never())->method('applyRule');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())->method('wrapInTransaction')->willReturnCallback(
            static fn (callable $operation): mixed => $operation(),
        );
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');
        $auditContextProvider = $this->createMock(AuditContextProvider::class);
        $auditContextProvider->expects(self::never())->method('getActorUserId');

        $result = $this->action($entityManager, $transactionRepository, $autoRuleService, new AutoRuleDispatchGuard(), $auditContextProvider)((string) $company->getId(), (string) $transaction->getId(), Uuid::uuid4()->toString());

        self::assertSame([
            'ok' => false,
            'message' => 'Подходящее правило не найдено',
        ], $result);
    }

    public function testManualApplyFlushesOnceWithPartialConflictAndDispatchSuppressed(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        $rule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Winner',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build(),
        );

        $transactionRepository = $this->createMock(CashTransactionRepository::class);
        $transactionRepository->method('findOneByIdAndCompanyIdForUpdate')
            ->with($transaction->getId(), $company->getId())
            ->willReturn($transaction);
        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->method('getSkipReason')->willReturn(null);
        $conflictingRule = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Conflicting project rule',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            $rule->getCashflowCategory(),
        );
        $match = new CashTransactionAutoRuleMatchResult(
            $rule,
            [$conflictingRule],
            winners: ['cashflowCategory' => $rule],
            conflicts: ['projectDirection' => [$conflictingRule]],
        );
        $applicationPlan = new CashTransactionAutoRuleApplicationPlan(
            $rule,
            ['cashflowCategory' => ['before' => null, 'after' => $rule->getCashflowCategory()?->getId()]],
            $rule->getCashflowCategory(),
            null,
            null,
        );
        $autoRuleService->method('match')->willReturn($match);
        $autoRuleService->expects(self::once())
            ->method('applyRule')
            ->with($rule, $transaction, $match)
            ->willReturn($applicationPlan);
        $dispatchGuard = new AutoRuleDispatchGuard();
        $actorUserId = Uuid::uuid4()->toString();
        $auditContextProvider = $this->createMock(AuditContextProvider::class);
        $auditContextProvider->method('getActorUserId')->willReturn($actorUserId);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $inTransaction = false;
        $entityManager->expects(self::once())->method('wrapInTransaction')->willReturnCallback(
            static function (callable $operation) use (&$inTransaction): mixed {
                $inTransaction = true;
                try {
                    return $operation();
                } finally {
                    $inTransaction = false;
                }
            },
        );
        // GlitchTip #414: блокирующее чтение — внутри транзакции, иначе блокировка не держится до flush.
        $transactionRepository = $this->createMock(CashTransactionRepository::class);
        $transactionRepository->expects(self::once())
            ->method('findOneByIdAndCompanyIdForUpdate')
            ->with($transaction->getId(), $company->getId())
            ->willReturnCallback(static function () use (&$inTransaction, $transaction): CashTransaction {
                self::assertTrue($inTransaction, 'Транзакция ДДС читается под блокировкой вне wrapInTransaction.');

                return $transaction;
            });
        $entityManager->expects(self::once())
            ->method('persist')
            ->with(self::callback(static function (object $entity) use ($company, $transaction, $applicationPlan, $actorUserId): bool {
                if (!$entity instanceof AuditLog) {
                    return false;
                }

                $diff = $entity->getDiff();
                $correlationId = $diff['correlationId'] ?? null;

                return $entity->getCompanyId() === $company->getId()
                    && CashTransaction::class === $entity->getEntityClass()
                    && $entity->getEntityId() === $transaction->getId()
                    && is_string($correlationId)
                    && Uuid::isValid($correlationId)
                    && $diff === $applicationPlan->auditDiff($correlationId)
                    && $entity->getActorUserId() === $actorUserId;
            }));
        $entityManager->expects(self::once())
            ->method('flush')
            ->willReturnCallback(static function () use ($dispatchGuard, $applicationPlan): void {
                self::assertTrue($dispatchGuard->isSuppressed());
                self::assertSame($applicationPlan, $dispatchGuard->getApplicationPlan());
            });

        $result = $this->action($entityManager, $transactionRepository, $autoRuleService, $dispatchGuard, $auditContextProvider)((string) $company->getId(), (string) $transaction->getId(), (string) $rule->getId());

        self::assertTrue($result['changed'] ?? null);
    }

    public function testManualApplyReportsSkipReasonWithoutWriting(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        [$transactionRepository, $entityManager] = $this->context($transaction);
        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->method('getSkipReason')->willReturn(CashTransactionAutoRuleSkipReason::MANUAL_SPLIT);
        $autoRuleService->expects(self::never())->method('match');

        $result = $this->action($entityManager, $transactionRepository, $autoRuleService, new AutoRuleDispatchGuard(), $this->createMock(AuditContextProvider::class))((string) $company->getId(), (string) $transaction->getId(), '');

        self::assertSame([
            'ok' => false,
            'changed' => false,
            'reason' => CashTransactionAutoRuleSkipReason::MANUAL_SPLIT->value,
            'message' => CashTransactionAutoRuleSkipReason::MANUAL_SPLIT->label(),
        ], $result);
    }

    public function testManualApplyReportsFullConflictWithoutWriting(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transaction = CashTransactionBuilder::aCashTransaction()->forCompany($company)->build();
        [$transactionRepository, $entityManager] = $this->context($transaction);
        $conflicting = new CashTransactionAutoRule(
            Uuid::uuid4()->toString(),
            $company,
            'Conflicting',
            CashTransactionAutoRuleAction::FILL,
            CashTransactionAutoRuleOperationType::ANY,
            CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->build(),
        );
        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->method('getSkipReason')->willReturn(null);
        $autoRuleService->method('match')->willReturn(new CashTransactionAutoRuleMatchResult(
            null,
            [$conflicting],
            conflicts: ['cashflowCategory' => [$conflicting]],
        ));
        $autoRuleService->expects(self::never())->method('applyRule');

        $result = $this->action($entityManager, $transactionRepository, $autoRuleService, new AutoRuleDispatchGuard(), $this->createMock(AuditContextProvider::class))((string) $company->getId(), (string) $transaction->getId(), '');

        self::assertSame([
            'ok' => false,
            'changed' => false,
            'reason' => 'conflict',
            'message' => 'Все найденные поля конфликтуют и не будут изменены',
        ], $result);
    }

    /**
     * @return array{CashTransactionRepository&\PHPUnit\Framework\MockObject\MockObject, EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function context(CashTransaction $transaction): array
    {
        $transactionRepository = $this->createMock(CashTransactionRepository::class);
        $transactionRepository->method('findOneByIdAndCompanyIdForUpdate')->willReturn($transaction);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');

        return [$transactionRepository, $entityManager];
    }

    public function testManualApplyReturnsNullForTransactionOutsideCompany(): void
    {
        $company = CompanyBuilder::aCompany()->build();
        $transactionRepository = $this->createMock(CashTransactionRepository::class);
        $transactionRepository->method('findOneByIdAndCompanyIdForUpdate')->willReturn(null);
        $autoRuleService = $this->createMock(CashTransactionAutoRuleService::class);
        $autoRuleService->expects(self::never())->method('match');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $operation): mixed => $operation());
        $entityManager->expects(self::never())->method('flush');

        self::assertNull($this->action($entityManager, $transactionRepository, $autoRuleService, new AutoRuleDispatchGuard(), $this->createMock(AuditContextProvider::class))((string) $company->getId(), Uuid::uuid4()->toString(), ''));
    }

    private function action(
        EntityManagerInterface $entityManager,
        CashTransactionRepository $transactionRepository,
        CashTransactionAutoRuleService $autoRuleService,
        AutoRuleDispatchGuard $dispatchGuard,
        AuditContextProvider $auditContextProvider,
    ): ApplyAutoRuleToTransactionAction {
        return new ApplyAutoRuleToTransactionAction(
            $entityManager,
            $transactionRepository,
            $autoRuleService,
            $dispatchGuard,
            $auditContextProvider,
            new CashTransactionSplitSynchronizer($entityManager, $auditContextProvider, new AutoRuleDispatchGuard(), new CashTransactionAutoRuleProvenanceResolver($this->createMock(AuditLogRepository::class), new NullLogger())),
            new CashAutoRuleConflictRecorder($this->createStub(Connection::class)),
            new CashAutoRuleConfirmation('test'),
        );
    }
}
