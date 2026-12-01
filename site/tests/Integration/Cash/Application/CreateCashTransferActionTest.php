<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Analytics\Infrastructure\Cache\SnapshotCacheInvalidator;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\DTO\CashTransactionSplitsInput;
use App\Cash\Application\DTO\CreateCashTransferCommand;
use App\Cash\Application\DTO\CreateCashTransferResult;
use App\Cash\Application\DTO\UpdateCashTransferCommand;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Application\Transaction\BulkDeleteCashTransactionsAction;
use App\Cash\Application\Transaction\DeleteCashTransactionAction;
use App\Cash\Application\Transaction\RestoreCashTransactionAction;
use App\Cash\Application\Transaction\SaveCashTransactionSplitsAction;
use App\Cash\Application\Transaction\UpdateCashTransactionAction;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\CashTransferConcurrentModificationException;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Cash\Exception\OpeningBalanceDateInFutureException;
use App\Cash\Facade\CashFacade;
use App\Cash\Repository\Accounts\MoneyAccountDailyBalanceRepository;
use App\Cash\Repository\PaymentPlan\PaymentPlanMatchRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;
use App\Report\Cashflow\CashflowReportBuilder;
use App\Report\Cashflow\CashflowReportParams;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\ArrayParameterType;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class CreateCashTransferActionTest extends IntegrationTestCase
{
    use CashTransferFixtures;

    private CashFacade $cashFacade;
    private CashTransferRepository $transferRepository;
    private CashTransactionRepository $transactionRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashFacade = self::getContainer()->get(CashFacade::class);
        $this->transferRepository = self::getContainer()->get(CashTransferRepository::class);
        $this->transactionRepository = self::getContainer()->get(CashTransactionRepository::class);
    }

    public function testCreatesCrossCurrencyTransferWithTechnicalLegs(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture(
            'RUB',
            'USD',
            sourceType: MoneyAccountType::CASH,
            targetType: MoneyAccountType::EWALLET,
        );
        $date = new \DateTimeImmutable('2026-08-09');

        $result = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: $date,
            idempotencyKey: 'create-transfer-1',
            description: 'Покупка долларов',
        ));

        self::assertTrue($result->created);
        self::assertFalse($result->duplicate);
        $transfer = $this->transferRepository->find($result->transferId);
        $source = $this->transactionRepository->find($result->sourceTransactionId);
        $target = $this->transactionRepository->find($result->targetTransactionId);

        self::assertNotNull($transfer);
        self::assertNotNull($source);
        self::assertNotNull($target);
        self::assertSame(CashDirection::OUTFLOW, $source->getDirection());
        self::assertSame(CashDirection::INFLOW, $target->getDirection());
        self::assertSame('9500.00', $source->getAmount());
        self::assertSame('100.00', $target->getAmount());
        self::assertSame('RUB', $source->getCurrency());
        self::assertSame('USD', $target->getCurrency());
        self::assertSame(MoneyAccountType::CASH, $source->getMoneyAccount()->getType());
        self::assertSame(MoneyAccountType::EWALLET, $target->getMoneyAccount()->getType());
        self::assertTrue($source->isTransfer());
        self::assertTrue($target->isTransfer());
        self::assertSame('Покупка долларов', $source->getDescription());
        self::assertSame('Покупка долларов', $target->getDescription());
        self::assertCount(1, $source->getSplits());
        self::assertCount(1, $target->getSplits());
        self::assertSame(CashflowCategory::CODE_TECHNICAL_OUT, $source->getSingleSplitCategory()?->getSystemCode());
        self::assertSame(CashflowCategory::CODE_TECHNICAL_IN, $target->getSingleSplitCategory()?->getSystemCode());
        self::assertSame('0.010526315789473684', $transfer->getEffectiveRate());
        self::assertSame('RUB', $transfer->getRateBaseCurrency());
        self::assertSame('USD', $transfer->getRateQuoteCurrency());
    }

    public function testCreatesTransferFromCommaDecimalAmountsThroughFacade(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');

        $result = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9 500,00',
            targetAmount: '100,00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-comma-decimal',
        ));

        $source = $this->transactionRepository->find($result->sourceTransactionId);
        $target = $this->transactionRepository->find($result->targetTransactionId);

        self::assertSame('9500.00', $source?->getAmount());
        self::assertSame('100.00', $target?->getAmount());
    }

    public function testCreatesSameCurrencyTransferWithoutFxMetadata(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('USD', 'USD');

        $result = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '100.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-same-currency',
        ));

        $transfer = $this->transferRepository->find($result->transferId);

        self::assertNotNull($transfer);
        self::assertNull($transfer->getEffectiveRate());
        self::assertNull($transfer->getRateBaseCurrency());
        self::assertNull($transfer->getRateQuoteCurrency());
        self::assertNull($transfer->getRateDate());
        self::assertNull($transfer->getRateSource());
    }

    public function testRejectsTargetAccountFromAnotherCompany(): void
    {
        [$company, $sourceAccount] = $this->fixture('RUB', 'USD');
        [, , $foreignAccount] = $this->fixture('RUB', 'USD');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счёт назначения не найден.');

        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $foreignAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-foreign',
        ));
    }

    public function testRejectsSameAccount(): void
    {
        [$company, $account] = $this->fixture('RUB', 'RUB');

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счета перевода должны различаться.');

        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $account->getId(),
            targetAccountId: (string) $account->getId(),
            sourceAmount: '100.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-same-account',
        ));
    }

    public function testRejectsInactiveAccount(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $targetAccount->setIsActive(false);
        $this->em->flush();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Переводы разрешены только между активными счетами.');

        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-inactive',
        ));
    }

    public function testRejectsDateBeforeAccountOpening(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $targetAccount->setOpeningBalanceDate(new \DateTimeImmutable('2026-08-10'));
        $this->em->flush();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Дата перевода не может быть раньше даты открытия счёта.');

        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-before-opening',
        ));
    }

    public function testRejectsClosedFinancialPeriod(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-10'));
        $this->em->flush();

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Период закрыт.');

        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-locked',
        ));
    }

    public function testRequiresStrictTechnicalCategories(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD', false);

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Системная категория ДДС CF_TECH_OUT не настроена.');

        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'create-transfer-categories',
        ));
    }

    public function testCreationIsIdempotentAndRunsTransferSideEffectsOnce(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $date = new \DateTimeImmutable('2026-08-09');
        $command = new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: $date,
            idempotencyKey: 'create-transfer-idempotent',
        );
        /** @var InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        $transport->reset();
        $cacheInvalidator = self::getContainer()->get(SnapshotCacheInvalidator::class);
        $versionBefore = $cacheInvalidator->resolveVersionForCompany($company);

        $created = $this->cashFacade->createTransfer($command);
        $versionAfterCreate = $cacheInvalidator->resolveVersionForCompany($company);
        $duplicate = $this->cashFacade->createTransfer($command);
        $versionAfterDuplicate = $cacheInvalidator->resolveVersionForCompany($company);

        self::assertTrue($created->created);
        self::assertTrue($duplicate->duplicate);
        self::assertSame($created->transferId, $duplicate->transferId);
        self::assertSame($created->sourceTransactionId, $duplicate->sourceTransactionId);
        self::assertSame($created->targetTransactionId, $duplicate->targetTransactionId);
        self::assertSame($versionBefore + 1, $versionAfterCreate);
        self::assertSame($versionAfterCreate, $versionAfterDuplicate);
        self::assertSame(1, $this->transferRepository->count(['company' => $company]));
        self::assertSame(2, $this->transactionRepository->count(['company' => $company]));
        self::assertCount(0, $transport->getSent(), 'Технические ноги не должны запускать автоправила.');

        $source = $this->transactionRepository->find($created->sourceTransactionId);
        $target = $this->transactionRepository->find($created->targetTransactionId);
        self::assertInstanceOf(CashTransaction::class, $source);
        self::assertInstanceOf(CashTransaction::class, $target);
        self::assertNull($source->getVatRatePercent());
        self::assertNull($source->getVatAmount());
        self::assertNull($target->getVatRatePercent());
        self::assertNull($target->getVatAmount());
        /** @var PaymentPlanMatchRepository $paymentPlanMatchRepository */
        $paymentPlanMatchRepository = self::getContainer()->get(PaymentPlanMatchRepository::class);
        self::assertNull($paymentPlanMatchRepository->findOneByTransactionAndCompanyId($source, (string) $company->getId()));
        self::assertNull($paymentPlanMatchRepository->findOneByTransactionAndCompanyId($target, (string) $company->getId()));

        /** @var MoneyAccountDailyBalanceRepository $balanceRepository */
        $balanceRepository = self::getContainer()->get(MoneyAccountDailyBalanceRepository::class);
        $sourceBalance = $balanceRepository->findOneBy(['company' => $company, 'moneyAccount' => $sourceAccount, 'date' => $date]);
        $targetBalance = $balanceRepository->findOneBy(['company' => $company, 'moneyAccount' => $targetAccount, 'date' => $date]);
        self::assertSame('-9500.00', $sourceBalance?->getClosingBalance());
        self::assertSame('100.00', $targetBalance?->getClosingBalance());

        $audits = $this->em->getRepository(AuditLog::class)->findBy([
            'entityClass' => CashTransfer::class,
            'entityId' => $created->transferId,
        ]);
        self::assertCount(1, $audits);
    }

    public function testRollsBackBothLegsWhenBalanceRecalculationFails(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $tomorrow = new \DateTimeImmutable('tomorrow');
        $sourceAccount->setOpeningBalanceDate($tomorrow);
        $targetAccount->setOpeningBalanceDate($tomorrow);
        $this->em->flush();

        try {
            $this->cashFacade->createTransfer(new CreateCashTransferCommand(
                companyId: (string) $company->getId(),
                sourceAccountId: (string) $sourceAccount->getId(),
                targetAccountId: (string) $targetAccount->getId(),
                sourceAmount: '9500.00',
                targetAmount: '100.00',
                occurredAt: $tomorrow,
                idempotencyKey: 'create-transfer-rollback',
            ));
            self::fail('Expected balance recalculation to reject a future opening date.');
        } catch (OpeningBalanceDateInFutureException) {
            // Expected after both legs have been flushed inside the transaction.
        }

        $connection = $this->em->getConnection();
        $companyId = (string) $company->getId();
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM cash_transfer WHERE company_id = :companyId',
            ['companyId' => $companyId],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM cash_transaction WHERE company_id = :companyId',
            ['companyId' => $companyId],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE company_id = :companyId AND entity_class IN (:transferClass, :transactionClass)',
            [
                'companyId' => $companyId,
                'transferClass' => CashTransfer::class,
                'transactionClass' => CashTransaction::class,
            ],
        ));
    }

    public function testDeletesAndRestoresWholeTransferWithAuditAndBalances(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: $date,
            idempotencyKey: 'transfer-lifecycle',
        ));
        $actorUserId = '22222222-2222-2222-2222-222222222222';
        $cacheInvalidator = self::getContainer()->get(SnapshotCacheInvalidator::class);
        $versionAfterCreate = $cacheInvalidator->resolveVersionForCompany($company);

        $this->cashFacade->deleteTransfer(
            (string) $company->getId(),
            $created->transferId,
            $actorUserId,
            'Исправление перевода',
        );

        $transfer = $this->transferRepository->find($created->transferId);
        $source = $this->transactionRepository->find($created->sourceTransactionId);
        $target = $this->transactionRepository->find($created->targetTransactionId);
        self::assertNotNull($transfer);
        self::assertNotNull($source);
        self::assertNotNull($target);
        self::assertTrue($transfer->isDeleted());
        self::assertTrue($source->isDeleted());
        self::assertTrue($target->isDeleted());
        self::assertSame($actorUserId, $transfer->getDeletedBy());
        self::assertSame('Исправление перевода', $transfer->getDeleteReason());
        self::assertSame($versionAfterCreate + 1, $cacheInvalidator->resolveVersionForCompany($company));
        $this->assertClosingBalance($company, $sourceAccount, $date, '0.00');
        $this->assertClosingBalance($company, $targetAccount, $date, '0.00');
        $this->assertLifecycleAudit($created->transferId, CashTransfer::class, AuditLogAction::SOFT_DELETE, $actorUserId);
        $this->assertLifecycleAudit($created->sourceTransactionId, CashTransaction::class, AuditLogAction::SOFT_DELETE, $actorUserId);
        $this->assertLifecycleAudit($created->targetTransactionId, CashTransaction::class, AuditLogAction::SOFT_DELETE, $actorUserId);

        $this->cashFacade->restoreTransfer((string) $company->getId(), $created->transferId, $actorUserId);

        self::assertFalse($transfer->isDeleted());
        self::assertFalse($source->isDeleted());
        self::assertFalse($target->isDeleted());
        self::assertSame($versionAfterCreate + 2, $cacheInvalidator->resolveVersionForCompany($company));
        $this->assertClosingBalance($company, $sourceAccount, $date, '-9500.00');
        $this->assertClosingBalance($company, $targetAccount, $date, '100.00');
        $this->assertLifecycleAudit($created->transferId, CashTransfer::class, AuditLogAction::RESTORE, $actorUserId);
        $this->assertLifecycleAudit($created->sourceTransactionId, CashTransaction::class, AuditLogAction::RESTORE, $actorUserId);
        $this->assertLifecycleAudit($created->targetTransactionId, CashTransaction::class, AuditLogAction::RESTORE, $actorUserId);
    }

    public function testLifecycleRejectsForeignCompanyAndClosedPeriod(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'EUR');
        [$foreignCompany] = $this->fixture('RUB', 'EUR');
        $created = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '10000.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'transfer-lifecycle-scope',
        ));

        try {
            $this->cashFacade->deleteTransfer((string) $foreignCompany->getId(), $created->transferId);
            self::fail('Foreign company must not resolve the transfer.');
        } catch (\DomainException $exception) {
            self::assertSame('Перевод не найден.', $exception->getMessage());
        }

        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-10'));
        $this->em->flush();

        try {
            $this->cashFacade->deleteTransfer((string) $company->getId(), $created->transferId);
            self::fail('Closed period must reject transfer deletion.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Период закрыт.', $exception->getMessage());
        }

        self::assertFalse($this->transferRepository->find($created->transferId)?->isDeleted());
        self::assertFalse($this->transactionRepository->find($created->sourceTransactionId)?->isDeleted());
        self::assertFalse($this->transactionRepository->find($created->targetTransactionId)?->isDeleted());
    }

    public function testLifecycleRollsBackWhenBalanceRecalculationFails(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $created = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'transfer-lifecycle-rollback',
        ));
        $sourceAccount->setOpeningBalanceDate(new \DateTimeImmutable('tomorrow'));
        $targetAccount->setOpeningBalanceDate(new \DateTimeImmutable('tomorrow'));
        $this->em->flush();
        $connection = $this->em->getConnection();

        try {
            $this->cashFacade->deleteTransfer((string) $company->getId(), $created->transferId);
            self::fail('Expected balance recalculation failure.');
        } catch (OpeningBalanceDateInFutureException) {
            // Expected after lifecycle rows were flushed inside the transaction.
        }

        self::assertFalse((bool) $connection->fetchOne(
            'SELECT deleted_at IS NOT NULL FROM cash_transfer WHERE id = :id',
            ['id' => $created->transferId],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM cash_transaction WHERE id IN (:sourceId, :targetId) AND deleted_at IS NOT NULL',
            ['sourceId' => $created->sourceTransactionId, 'targetId' => $created->targetTransactionId],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE entity_id IN (:transferId, :sourceId, :targetId) AND action = :action',
            [
                'transferId' => $created->transferId,
                'sourceId' => $created->sourceTransactionId,
                'targetId' => $created->targetTransactionId,
                'action' => AuditLogAction::SOFT_DELETE->value,
            ],
        ));
    }

    public function testUpdatesTransferInPlaceAndRecalculatesOldAndNewAccounts(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $newTargetAccount = $this->extraAccount($company, 'RUB');
        $oldDate = new \DateTimeImmutable('2026-08-09');
        $newDate = new \DateTimeImmutable('2026-08-08');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $oldDate, 'update-in-place');
        $transfer = $this->transferRepository->find($created->transferId);
        self::assertNotNull($transfer);
        $actorUserId = '33333333-3333-3333-3333-333333333333';
        $cacheInvalidator = self::getContainer()->get(SnapshotCacheInvalidator::class);
        $versionBefore = $cacheInvalidator->resolveVersionForCompany($company);
        $transactionRowsBefore = $this->countTransactionRows($company);

        $result = $this->cashFacade->updateTransfer(new UpdateCashTransferCommand(
            companyId: (string) $company->getId(),
            transferId: $created->transferId,
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $newTargetAccount->getId(),
            sourceAmount: '150,00',
            targetAmount: '150.00',
            occurredAt: $newDate,
            expectedVersion: $transfer->getVersionToken(),
            description: 'Исправленный перевод',
            actorUserId: $actorUserId,
        ));

        self::assertTrue($result->changed);
        self::assertSame($created->transferId, $result->transferId);
        $this->em->clear();
        $transfer = $this->transferRepository->find($created->transferId);
        self::assertNotNull($transfer);
        $source = $transfer->getSourceTransaction();
        $target = $transfer->getTargetTransaction();
        self::assertSame($created->sourceTransactionId, (string) $source->getId());
        self::assertSame($created->targetTransactionId, (string) $target->getId());
        self::assertSame((string) $newTargetAccount->getId(), (string) $target->getMoneyAccount()->getId());
        self::assertSame('150.00', $source->getAmount());
        self::assertSame('150.00', $target->getAmount());
        self::assertSame('2026-08-08', $source->getOccurredAt()->format('Y-m-d'));
        self::assertSame('2026-08-08', $target->getOccurredAt()->format('Y-m-d'));
        self::assertSame('Исправленный перевод', $source->getDescription());
        self::assertSame('Исправленный перевод', $target->getDescription());
        self::assertCount(1, $source->getSplits());
        self::assertCount(1, $target->getSplits());
        self::assertSame('150.00', $source->getSplitsTotal());
        self::assertSame(CashflowCategory::CODE_TECHNICAL_OUT, $source->getSingleSplitCategory()?->getSystemCode());
        self::assertSame(CashflowCategory::CODE_TECHNICAL_IN, $target->getSingleSplitCategory()?->getSystemCode());
        self::assertNull($transfer->getEffectiveRate());
        self::assertSame($transactionRowsBefore, $this->countTransactionRows($company));
        $this->assertClosingBalance($company, $sourceAccount, $newDate, '-150.00');
        $this->assertClosingBalance($company, $targetAccount, $oldDate, '0.00');
        $this->assertClosingBalance($company, $newTargetAccount, $oldDate, '150.00');
        self::assertSame($versionBefore + 1, $cacheInvalidator->resolveVersionForCompany($company));
        $this->assertLifecycleAudit($created->transferId, CashTransfer::class, AuditLogAction::UPDATE, $actorUserId);
        $this->assertLifecycleAudit($created->sourceTransactionId, CashTransaction::class, AuditLogAction::UPDATE, $actorUserId);
        $this->assertLifecycleAudit($created->targetTransactionId, CashTransaction::class, AuditLogAction::UPDATE, $actorUserId);
        $targetAudit = $this->em->getRepository(AuditLog::class)->findOneBy([
            'entityClass' => CashTransaction::class,
            'entityId' => $created->targetTransactionId,
            'action' => AuditLogAction::UPDATE,
        ]);
        self::assertInstanceOf(AuditLog::class, $targetAudit);
        self::assertSame(
            [(string) $targetAccount->getId(), (string) $newTargetAccount->getId()],
            $targetAudit->getDiff()['moneyAccountId'] ?? null,
        );
        self::assertSame(['100.00', '150.00'], $targetAudit->getDiff()['amount'] ?? null);
    }

    public function testUpdateMovesSourceAccountForwardAndDropsFxMetadata(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('USD', 'RUB');
        $newSourceAccount = $this->extraAccount($company, 'RUB');
        $oldDate = new \DateTimeImmutable('2026-08-09');
        $newDate = new \DateTimeImmutable('2026-08-11');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '9500.00', $oldDate, 'update-forward');

        $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $newSourceAccount, $targetAccount, '9500.00', '9500.00', $newDate));

        $this->em->clear();
        $transfer = $this->transferRepository->find($created->transferId);
        self::assertNotNull($transfer);
        self::assertSame((string) $newSourceAccount->getId(), (string) $transfer->getSourceTransaction()->getMoneyAccount()->getId());
        self::assertSame('RUB', $transfer->getSourceTransaction()->getCurrency());
        self::assertNull($transfer->getEffectiveRate());
        self::assertNull($transfer->getRateSource());
        // Старый счёт пересчитан со старой даты: перевода в его истории больше нет.
        $this->assertClosingBalance($company, $sourceAccount, $oldDate, '0.00');
        $this->assertClosingBalance($company, $targetAccount, $oldDate, '0.00');
        $this->assertClosingBalance($company, $targetAccount, $newDate, '9500.00');
        $this->assertClosingBalance($company, $newSourceAccount, $newDate, '-9500.00');
    }

    public function testUpdateRejectsAmountWithExtraFractionDigitsLikeCreate(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $date, 'update-scale');

        foreach (['100.005', '100.004', '0', '-1'] as $amount) {
            try {
                $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $targetAccount, $amount, $amount, $date));
                self::fail($amount.' must be rejected.');
            } catch (\DomainException) {
            }
        }

        $this->em->clear();
        self::assertSame('100.00', $this->transferRepository->find($created->transferId)?->getSourceTransaction()->getAmount());
    }

    public function testUpdateRecalculatesCrossCurrencyRate(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '9500.00', '100.00', $date, 'update-fx');

        $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $targetAccount, '10000.00', '100.00', $date));

        $this->em->clear();
        $transfer = $this->transferRepository->find($created->transferId);
        self::assertNotNull($transfer);
        self::assertSame(0, bccomp('0.01', (string) $transfer->getEffectiveRate(), 18));
        self::assertSame('RUB', $transfer->getRateBaseCurrency());
        self::assertSame('USD', $transfer->getRateQuoteCurrency());
        self::assertSame('10000.00', $transfer->getSourceTransaction()->getSplitsTotal());
        $this->assertClosingBalance($company, $sourceAccount, $date, '-10000.00');
    }

    public function testUpdateRejectsUnsupportedCurrencyPair(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('USD', 'RUB');
        $eurAccount = $this->extraAccount($company, 'EUR');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '9500.00', $date, 'update-pair');

        try {
            $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $eurAccount, '100.00', '90.00', $date));
            self::fail('USD→EUR must be rejected.');
        } catch (\DomainException) {
        }

        $this->em->clear();
        self::assertSame((string) $targetAccount->getId(), (string) $this->transferRepository->find($created->transferId)?->getTargetTransaction()->getMoneyAccount()->getId());
    }

    public function testUpdateRejectsStaleVersionWithoutChanges(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $date, 'update-stale');
        $staleVersion = $this->transferRepository->find($created->transferId)?->getVersionToken();
        self::assertNotNull($staleVersion);
        $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $targetAccount, '200.00', '200.00', $date));

        try {
            $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $targetAccount, '300.00', '300.00', $date, $staleVersion));
            self::fail('Stale version must be rejected.');
        } catch (CashTransferConcurrentModificationException) {
        }

        $this->em->clear();
        self::assertSame('200.00', $this->transferRepository->find($created->transferId)?->getSourceTransaction()->getAmount());
    }

    public function testRepeatedSameUpdateIsNoOp(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $date, 'update-repeat');
        $command = $this->updateCommand($company, $created->transferId, $sourceAccount, $targetAccount, '120.00', '120.00', $date);

        self::assertTrue($this->cashFacade->updateTransfer($command)->changed);
        $auditRows = $this->countAuditRows($created->transferId, $created->sourceTransactionId, $created->targetTransactionId);
        $cacheInvalidator = self::getContainer()->get(SnapshotCacheInvalidator::class);
        $version = $cacheInvalidator->resolveVersionForCompany($company);

        $repeat = $this->cashFacade->updateTransfer($command);

        self::assertFalse($repeat->changed);
        self::assertSame($created->transferId, $repeat->transferId);
        self::assertSame($auditRows, $this->countAuditRows($created->transferId, $created->sourceTransactionId, $created->targetTransactionId));
        self::assertSame($version, $cacheInvalidator->resolveVersionForCompany($company));
        $this->assertClosingBalance($company, $sourceAccount, $date, '-120.00');
    }

    public function testUpdateRejectsClosedPeriodByOldOrNewDate(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $beforeLock = new \DateTimeImmutable('2026-08-09');
        $afterLock = new \DateTimeImmutable('2026-08-12');
        $openTransfer = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $afterLock, 'update-period-new');
        $closedTransfer = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $beforeLock, 'update-period-old');
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-10'));
        $this->em->flush();

        foreach ([
            [$openTransfer->transferId, $beforeLock],
            [$closedTransfer->transferId, $afterLock],
        ] as [$transferId, $newDate]) {
            try {
                $this->cashFacade->updateTransfer($this->updateCommand($company, $transferId, $sourceAccount, $targetAccount, '100.00', '100.00', $newDate));
                self::fail('Closed period must reject transfer update.');
            } catch (FinancePeriodLockedException) {
            }
        }

        $this->em->clear();
        self::assertSame('2026-08-12', $this->transferRepository->find($openTransfer->transferId)?->getSourceTransaction()->getOccurredAt()->format('Y-m-d'));
        self::assertSame('2026-08-09', $this->transferRepository->find($closedTransfer->transferId)?->getSourceTransaction()->getOccurredAt()->format('Y-m-d'));
    }

    public function testUpdateRejectsForeignCompanyDeletedTransferAndInactiveAccount(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        [$foreignCompany] = $this->fixture('RUB', 'RUB');
        $inactiveAccount = $this->extraAccount($company, 'RUB');
        $inactiveAccount->setIsActive(false);
        $this->em->flush();
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $date, 'update-reject');

        $cases = [
            'foreign company' => fn () => $this->cashFacade->updateTransfer($this->updateCommand($foreignCompany, $created->transferId, $sourceAccount, $targetAccount, '100.00', '100.00', $date, 'any')),
            'inactive account' => fn () => $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $inactiveAccount, '100.00', '100.00', $date)),
        ];
        foreach ($cases as $case => $call) {
            try {
                $call();
                self::fail($case.' must be rejected.');
            } catch (\DomainException) {
            }
        }

        $this->cashFacade->deleteTransfer((string) $company->getId(), $created->transferId);
        try {
            $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $targetAccount, '200.00', '200.00', $date));
            self::fail('Deleted transfer must be rejected.');
        } catch (\DomainException $exception) {
            self::assertSame('Удалённый перевод редактировать нельзя.', $exception->getMessage());
        }

        $this->em->clear();
        self::assertSame('100.00', $this->transferRepository->find($created->transferId)?->getSourceTransaction()->getAmount());
    }

    public function testUpdateRollsBackWhenBalanceRecalculationFails(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $newTargetAccount = $this->extraAccount($company, 'RUB');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->createTransfer($company, $sourceAccount, $targetAccount, '100.00', '100.00', $date, 'update-rollback');
        // Старый счёт уходит из перевода и не проходит проверку счетов, но пересчитывается.
        $targetAccount->setOpeningBalanceDate(new \DateTimeImmutable('tomorrow'));
        $this->em->flush();

        try {
            $this->cashFacade->updateTransfer($this->updateCommand($company, $created->transferId, $sourceAccount, $newTargetAccount, '100.00', '100.00', $date));
            self::fail('Expected balance recalculation failure.');
        } catch (OpeningBalanceDateInFutureException) {
        }

        $connection = $this->em->getConnection();
        self::assertSame((string) $targetAccount->getId(), $connection->fetchOne(
            'SELECT money_account_id FROM cash_transaction WHERE id = :id',
            ['id' => $created->targetTransactionId],
        ));
        self::assertSame(0, (int) $connection->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE entity_id IN (:transferId, :sourceId, :targetId) AND action = :action',
            [
                'transferId' => $created->transferId,
                'sourceId' => $created->sourceTransactionId,
                'targetId' => $created->targetTransactionId,
                'action' => AuditLogAction::UPDATE->value,
            ],
        ));
    }

    public function testGenericTransactionMutationsRejectAggregateLeg(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'USD');
        $created = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '9500.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'transfer-generic-guard',
        ));
        $source = $this->transactionRepository->find($created->sourceTransactionId);
        self::assertInstanceOf(CashTransaction::class, $source);

        $service = self::getContainer()->get(CashTransactionService::class);
        $update = self::getContainer()->get(UpdateCashTransactionAction::class);
        $delete = self::getContainer()->get(DeleteCashTransactionAction::class);
        $restore = self::getContainer()->get(RestoreCashTransactionAction::class);
        foreach ([
            static fn () => $update($source, new CashTransactionDTO()),
            static fn () => $delete($source),
            static fn () => $restore($source),
        ] as $mutation) {
            try {
                $mutation();
                self::fail('Aggregate leg mutation must be rejected.');
            } catch (\DomainException $exception) {
                self::assertStringContainsString('Операцию перевода нельзя изменить отдельно.', $exception->getMessage());
            }
        }

        try {
            self::getContainer()->get(SaveCashTransactionSplitsAction::class)(
                $source,
                new CashTransactionSplitsInput(),
            );
            self::fail('Aggregate leg split mutation must be rejected.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Разбивку операции перевода нельзя изменить отдельно.', $exception->getMessage());
        }

        try {
            self::getContainer()->get(BulkDeleteCashTransactionsAction::class)(
                $company,
                [$created->sourceTransactionId],
                null,
            );
            self::fail('Bulk delete must reject an aggregate leg.');
        } catch (\DomainException $exception) {
            self::assertStringContainsString('Операции перевода нельзя удалить отдельно.', $exception->getMessage());
        }

        $legacy = new CashTransaction(
            Uuid::uuid4()->toString(),
            $company,
            $sourceAccount,
            CashDirection::OUTFLOW,
            '1.00',
            'RUB',
            new \DateTimeImmutable('2026-08-09'),
        );
        $legacy->setIsTransfer(true);
        $this->em->persist($legacy);
        $this->em->flush();

        $service->assertStandaloneTransaction($legacy);
        self::assertFalse($legacy->isDeleted());
    }

    public function testCashflowReportNetsSameCurrencyTechnicalLegs(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('USD', 'USD');
        $date = new \DateTimeImmutable('2026-08-09');
        $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '100.00',
            targetAmount: '100.00',
            occurredAt: $date,
            idempotencyKey: 'transfer-report-same-currency',
        ));

        $payload = $this->cashflowReport($company, $date);
        $categories = self::getContainer()->get(CashflowCategoryRepository::class);
        $root = $categories->findOneByCompanyAndCode($company, CashflowCategory::CODE_TECHNICAL);
        $out = $categories->findOneByCompanyAndCode($company, CashflowCategory::CODE_TECHNICAL_OUT);
        $in = $categories->findOneByCompanyAndCode($company, CashflowCategory::CODE_TECHNICAL_IN);
        self::assertNotNull($root);
        self::assertNotNull($out);
        self::assertNotNull($in);

        self::assertSame(-100.0, $payload['categoryTotals'][$out->getId()]['totals']['USD'][0]);
        self::assertSame(100.0, $payload['categoryTotals'][$in->getId()]['totals']['USD'][0]);
        self::assertSame(0.0, $payload['categoryTotals'][$root->getId()]['totals']['USD'][0]);
        self::assertSame(0.0, $payload['closings']['USD'][0]);
    }

    public function testCashflowReportKeepsCrossCurrencyLegsSeparateAndExcludesDeletedPair(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'EUR');
        $date = new \DateTimeImmutable('2026-08-09');
        $created = $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '10000.00',
            targetAmount: '100.00',
            occurredAt: $date,
            idempotencyKey: 'transfer-report-cross-currency',
        ));
        $categories = self::getContainer()->get(CashflowCategoryRepository::class);
        $root = $categories->findOneByCompanyAndCode($company, CashflowCategory::CODE_TECHNICAL);
        self::assertNotNull($root);

        $payload = $this->cashflowReport($company, $date);
        self::assertSame(-10000.0, $payload['categoryTotals'][$root->getId()]['totals']['RUB'][0]);
        self::assertSame(100.0, $payload['categoryTotals'][$root->getId()]['totals']['EUR'][0]);
        self::assertSame(-10000.0, $payload['closings']['RUB'][0]);
        self::assertSame(100.0, $payload['closings']['EUR'][0]);

        $this->cashFacade->deleteTransfer((string) $company->getId(), $created->transferId);
        $deletedPayload = $this->cashflowReport($company, $date);

        self::assertSame([], $deletedPayload['categoryTotals'][$root->getId()]['totals']);
        self::assertSame(0.0, $deletedPayload['closings']['RUB'][0]);
        self::assertSame(0.0, $deletedPayload['closings']['EUR'][0]);
    }

    /**
     * @return array<string, mixed>
     */
    private function cashflowReport(Company $company, \DateTimeImmutable $date): array
    {
        return self::getContainer()->get(CashflowReportBuilder::class)->build(new CashflowReportParams(
            $company,
            'day',
            $date,
            $date,
        ));
    }

    private function assertClosingBalance(
        Company $company,
        MoneyAccount $account,
        \DateTimeImmutable $date,
        string $expected,
    ): void {
        $closingBalance = $this->em->getConnection()->fetchOne(
            'SELECT closing_balance FROM money_account_daily_balance'
            .' WHERE company_id = :companyId AND money_account_id = :accountId AND date = :date',
            [
                'companyId' => $company->getId(),
                'accountId' => $account->getId(),
                'date' => $date->format('Y-m-d'),
            ],
        );

        self::assertSame($expected, $closingBalance);
    }

    private function assertLifecycleAudit(
        string $entityId,
        string $entityClass,
        AuditLogAction $action,
        string $actorUserId,
    ): void {
        $audits = $this->em->getRepository(AuditLog::class)->findBy([
            'entityClass' => $entityClass,
            'entityId' => $entityId,
            'action' => $action,
        ]);

        self::assertCount(1, $audits);
        self::assertSame($actorUserId, $audits[0]->getActorUserId());
    }

    private function createTransfer(
        Company $company,
        MoneyAccount $sourceAccount,
        MoneyAccount $targetAccount,
        string $sourceAmount,
        string $targetAmount,
        \DateTimeImmutable $date,
        string $idempotencyKey,
    ): CreateCashTransferResult {
        return $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: $sourceAmount,
            targetAmount: $targetAmount,
            occurredAt: $date,
            idempotencyKey: $idempotencyKey,
        ));
    }

    private function updateCommand(
        Company $company,
        string $transferId,
        MoneyAccount $sourceAccount,
        MoneyAccount $targetAccount,
        string $sourceAmount,
        string $targetAmount,
        \DateTimeImmutable $date,
        ?string $expectedVersion = null,
    ): UpdateCashTransferCommand {
        if (null === $expectedVersion) {
            $this->em->clear();
            $expectedVersion = $this->transferRepository->find($transferId)?->getVersionToken() ?? 'missing';
        }

        return new UpdateCashTransferCommand(
            companyId: (string) $company->getId(),
            transferId: $transferId,
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: $sourceAmount,
            targetAmount: $targetAmount,
            occurredAt: $date,
            expectedVersion: $expectedVersion,
        );
    }

    private function countTransactionRows(Company $company): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM cash_transaction WHERE company_id = :companyId',
            ['companyId' => $company->getId()],
        );
    }

    private function countAuditRows(string ...$entityIds): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM audit_log WHERE entity_id IN (:ids)',
            ['ids' => $entityIds],
            ['ids' => ArrayParameterType::STRING],
        );
    }
}
