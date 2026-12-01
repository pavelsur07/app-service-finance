<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\DTO\CreateCashTransferCommand;
use App\Cash\Application\DTO\CreateCashTransferResult;
use App\Cash\Application\DTO\UpdateCashTransferCommand;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Exception\CashTransferConcurrentModificationException;
use App\Cash\Facade\CashFacade;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;
use App\Tests\Integration\Ingestion\Application\PruneRawRecordsLockingTest;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\DriverManager;

/**
 * Конкурентная правка перевода: данные закоммичены (без DAMA rollback), чтобы
 * второе соединение видело строки и могло держать блокировку.
 */
final class UpdateCashTransferLockingTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    private CashFacade $cashFacade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashFacade = self::getContainer()->get(CashFacade::class);
    }

    public function testUpdateWaitsForTransferRowLockedByAnotherTransaction(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $created = $this->create($company, $sourceAccount, $targetAccount);
        $command = $this->command($company, $created, $sourceAccount, $targetAccount, '200.00');

        $competitor = DriverManager::getConnection($this->connection->getParams());
        $competitor->beginTransaction();
        $competitor->executeQuery('SELECT id FROM cash_transfer WHERE id = :id FOR UPDATE', ['id' => $created->transferId]);

        try {
            $this->connection->executeStatement("SET lock_timeout = '250ms'");
            $failed = false;
            try {
                $this->cashFacade->updateTransfer($command);
            } catch (\Throwable $exception) {
                if (!PruneRawRecordsLockingTest::isLockTimeout($exception)) {
                    throw $exception;
                }
                $failed = true;
            }

            self::assertTrue($failed, 'Правка обязана ждать блокировку строки перевода.');
            self::assertSame('100.00', $competitor->fetchOne(
                'SELECT amount FROM cash_transaction WHERE id = :id',
                ['id' => $created->sourceTransactionId],
            ));
        } finally {
            $this->connection->executeStatement('SET lock_timeout = 0');
            $competitor->rollBack();
            $competitor->close();
        }
    }

    /**
     * Контроллер загружает перевод до Action; чужая правка, закоммиченная
     * после этого, должна быть замечена под блокировкой, а не затёрта.
     */
    public function testUpdateDetectsChangeCommittedAfterAggregateWasLoaded(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $created = $this->create($company, $sourceAccount, $targetAccount);
        $this->em->clear();
        $command = $this->command($company, $created, $sourceAccount, $targetAccount, '200.00');
        // Агрегат остаётся в identity map с прежним состоянием, как после контроллера.
        self::getContainer()->get(CashTransferRepository::class)->findOneByIdAndCompanyId($created->transferId, (string) $company->getId());

        $competitor = DriverManager::getConnection($this->connection->getParams());
        try {
            $competitor->executeStatement(
                "UPDATE cash_transaction SET description = 'Чужая правка' WHERE id IN (:sourceId, :targetId)",
                ['sourceId' => $created->sourceTransactionId, 'targetId' => $created->targetTransactionId],
            );
        } finally {
            $competitor->close();
        }

        try {
            $this->cashFacade->updateTransfer($command);
            self::fail('Чужая правка должна дать конфликт версии.');
        } catch (CashTransferConcurrentModificationException) {
        }

        self::assertSame('100.00', $this->connection->fetchOne(
            'SELECT amount FROM cash_transaction WHERE id = :id',
            ['id' => $created->sourceTransactionId],
        ));
    }

    /**
     * Удаление после параллельной правки пересчитывает счёт, на котором нога
     * находится под блокировкой, а не счёт из устаревшей identity map.
     */
    public function testDeleteRecalculatesAccountChangedAfterAggregateWasLoaded(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $newTargetAccount = $this->extraAccount($company, 'RUB');
        $created = $this->create($company, $sourceAccount, $targetAccount);
        $this->em->clear();
        $loaded = self::getContainer()->get(CashTransferRepository::class)->findOneByIdAndCompanyId($created->transferId, (string) $company->getId());
        self::assertNotNull($loaded);
        // Ноги инициализированы до чужой правки — как после preflight или страницы перевода.
        $loaded->getSourceTransaction()->getAmount();
        $loaded->getTargetTransaction()->getAmount();

        $competitor = DriverManager::getConnection($this->connection->getParams());
        try {
            $competitor->executeStatement(
                'UPDATE cash_transaction SET money_account_id = :accountId WHERE id = :id',
                ['accountId' => (string) $newTargetAccount->getId(), 'id' => $created->targetTransactionId],
            );
            $competitor->executeStatement(
                'INSERT INTO money_account_daily_balance (id, company_id, money_account_id, date, opening_balance, inflow, outflow, closing_balance, currency)
                 SELECT gen_random_uuid(), company_id, :accountId, date, opening_balance, inflow, outflow, closing_balance, currency
                 FROM money_account_daily_balance WHERE money_account_id = :oldAccountId',
                ['accountId' => (string) $newTargetAccount->getId(), 'oldAccountId' => (string) $targetAccount->getId()],
            );
        } finally {
            $competitor->close();
        }

        $this->cashFacade->deleteTransfer((string) $company->getId(), $created->transferId);

        self::assertSame('0.00', $this->connection->fetchOne(
            "SELECT closing_balance FROM money_account_daily_balance WHERE money_account_id = :accountId AND date = '2026-08-09'",
            ['accountId' => (string) $newTargetAccount->getId()],
        ));
    }

    /**
     * «Изменений нет» решается после блокировки: прежние значения формы против
     * чужой закоммиченной правки — конфликт, а не молчаливый no-op.
     */
    public function testResubmittingOldValuesAfterForeignChangeIsConflictNotNoOp(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $created = $this->create($company, $sourceAccount, $targetAccount);
        $this->em->clear();
        $command = $this->command($company, $created, $sourceAccount, $targetAccount, '100.00');

        $competitor = DriverManager::getConnection($this->connection->getParams());
        try {
            $competitor->executeStatement(
                'UPDATE cash_transaction SET amount = 150.00 WHERE id IN (:sourceId, :targetId)',
                ['sourceId' => $created->sourceTransactionId, 'targetId' => $created->targetTransactionId],
            );
            $competitor->executeStatement(
                'UPDATE cash_transaction_split SET amount = 150.00 WHERE cash_transaction_id IN (:sourceId, :targetId)',
                ['sourceId' => $created->sourceTransactionId, 'targetId' => $created->targetTransactionId],
            );
        } finally {
            $competitor->close();
        }

        $this->expectException(CashTransferConcurrentModificationException::class);

        $this->cashFacade->updateTransfer($command);
    }

    /**
     * Форма открыта в состоянии A, в identity map — B, в БД уже C, и команда
     * отправляет C: это повтор применённой правки, а не конфликт.
     */
    public function testResubmittingAlreadyCommittedStateIsNoOpDespiteStaleIdentityMap(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $created = $this->create($company, $sourceAccount, $targetAccount);
        $this->em->clear();
        $commandC = $this->command($company, $created, $sourceAccount, $targetAccount, '150.00');
        $this->setLegAmount($created, '120.00');
        $this->em->clear();
        $loaded = self::getContainer()->get(CashTransferRepository::class)->findOneByIdAndCompanyId($created->transferId, (string) $company->getId());
        self::assertNotNull($loaded);
        $loaded->getSourceTransaction()->getAmount();
        $loaded->getTargetTransaction()->getAmount();
        $this->setLegAmount($created, '150.00');

        $result = $this->cashFacade->updateTransfer($commandC);

        self::assertFalse($result->changed);
    }

    /**
     * Закрытие периода (UPDATE companies) и правка сериализуются на строке
     * компании: правка ждёт незакоммиченное закрытие, а не проходит мимо него.
     */
    public function testUpdateWaitsForUncommittedPeriodClose(): void
    {
        [$company, $sourceAccount, $targetAccount] = $this->fixture('RUB', 'RUB');
        $created = $this->create($company, $sourceAccount, $targetAccount);
        $command = $this->command($company, $created, $sourceAccount, $targetAccount, '200.00');

        $competitor = DriverManager::getConnection($this->connection->getParams());
        $competitor->beginTransaction();
        $competitor->executeStatement(
            "UPDATE companies SET finance_lock_before = '2026-08-10' WHERE id = :id",
            ['id' => (string) $company->getId()],
        );

        try {
            $this->connection->executeStatement("SET lock_timeout = '250ms'");
            $failed = false;
            try {
                $this->cashFacade->updateTransfer($command);
            } catch (\Throwable $exception) {
                if (!PruneRawRecordsLockingTest::isLockTimeout($exception)) {
                    throw $exception;
                }
                $failed = true;
            }

            self::assertTrue($failed, 'Правка обязана ждать незакоммиченное закрытие периода.');
        } finally {
            $this->connection->executeStatement('SET lock_timeout = 0');
            $competitor->rollBack();
            $competitor->close();
        }
    }

    private function setLegAmount(CreateCashTransferResult $created, string $amount): void
    {
        $competitor = DriverManager::getConnection($this->connection->getParams());
        try {
            $ids = ['sourceId' => $created->sourceTransactionId, 'targetId' => $created->targetTransactionId];
            $competitor->executeStatement('UPDATE cash_transaction SET amount = :amount WHERE id IN (:sourceId, :targetId)', ['amount' => $amount] + $ids);
            $competitor->executeStatement('UPDATE cash_transaction_split SET amount = :amount WHERE cash_transaction_id IN (:sourceId, :targetId)', ['amount' => $amount] + $ids);
        } finally {
            $competitor->close();
        }
    }

    private function create(Company $company, MoneyAccount $sourceAccount, MoneyAccount $targetAccount): CreateCashTransferResult
    {
        return $this->cashFacade->createTransfer(new CreateCashTransferCommand(
            companyId: (string) $company->getId(),
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: '100.00',
            targetAmount: '100.00',
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            idempotencyKey: 'transfer-locking',
        ));
    }

    private function command(
        Company $company,
        CreateCashTransferResult $created,
        MoneyAccount $sourceAccount,
        MoneyAccount $targetAccount,
        string $amount,
    ): UpdateCashTransferCommand {
        $transfer = self::getContainer()->get(CashTransferRepository::class)->find($created->transferId);
        self::assertNotNull($transfer);

        return new UpdateCashTransferCommand(
            companyId: (string) $company->getId(),
            transferId: $created->transferId,
            sourceAccountId: (string) $sourceAccount->getId(),
            targetAccountId: (string) $targetAccount->getId(),
            sourceAmount: $amount,
            targetAmount: $amount,
            occurredAt: new \DateTimeImmutable('2026-08-09'),
            expectedVersion: $transfer->getVersionToken(),
        );
    }
}
