<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Cash\Application\AddCashTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Transaction\DeleteCashTransactionAction;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;

final class CashPeriodLockTest extends PostgresResetTestCase
{
    use CashTransferFixtures;

    public function testDeleteRejectsCloseCommittedByAnotherConnection(): void
    {
        $transaction = $this->transaction();
        $writer = DriverManager::getConnection($this->connection->getParams());
        $companyId = $transaction->getCompany()->getId();
        $writer->executeStatement("UPDATE companies SET finance_lock_before = '2026-03-02' WHERE id = ?", [$companyId]);

        try {
            self::getContainer()->get(DeleteCashTransactionAction::class)($transaction);
            self::fail('Ожидался отказ для закрытого периода.');
        } catch (FinancePeriodLockedException) {
            self::assertNull($writer->fetchOne('SELECT deleted_at FROM cash_transaction WHERE id = ?', [$transaction->getId()]));
        } finally {
            $writer->close();
        }
    }

    public function testManualAutoRuleRejectsClosedPeriodWithStaleCompany(): void
    {
        $transaction = $this->transaction();
        $companyId = (string) $transaction->getCompany()->getId();
        $writer = DriverManager::getConnection($this->connection->getParams());
        try {
            $writer->executeStatement("UPDATE companies SET finance_lock_before = '2026-03-02' WHERE id = ?", [$companyId]);
            $result = self::getContainer()->get(\App\Cash\Application\AutoRule\ApplyAutoRuleToTransactionAction::class)(
                $companyId,
                (string) $transaction->getId(),
                '',
            );
            self::assertSame('SKIPPED_LOCKED_PERIOD', $result['reason'] ?? null);
            self::assertNull($writer->fetchOne('SELECT cashflow_category_id FROM cash_transaction WHERE id = ?', [$transaction->getId()]));
        } finally {
            $writer->close();
        }
    }

    public function testCloseWaitsForWriteOnBoundaryDate(): void
    {
        $transaction = $this->transaction();
        $companyId = $transaction->getCompany()->getId();
        $writer = DriverManager::getConnection($this->connection->getParams());
        $writer->executeStatement("UPDATE companies SET finance_lock_before = '2026-03-01' WHERE id = ?", [$companyId]);
        $writer->executeStatement("SET lock_timeout = '250ms'");

        try {
            $this->connection->transactional(function () use ($transaction, $writer, $companyId): void {
                self::getContainer()->get(DeleteCashTransactionAction::class)($transaction);
                try {
                    $writer->executeStatement("UPDATE companies SET finance_lock_before = '2026-03-02' WHERE id = ?", [$companyId]);
                    self::fail('Закрытие должно ожидать commit записи.');
                } catch (DriverException $exception) {
                    self::assertSame('55P03', $exception->getSQLState());
                    self::assertTrue($transaction->isDeleted());
                }
            });
            self::assertSame(1, $writer->executeStatement("UPDATE companies SET finance_lock_before = '2026-03-02' WHERE id = ?", [$companyId]));
        } finally {
            $writer->close();
        }
    }

    private function transaction(): CashTransaction
    {
        [$company, $account] = $this->fixture('RUB', 'RUB');
        $dto = new CashTransactionDTO();
        $dto->companyId = (string) $company->getId();
        $dto->moneyAccountId = (string) $account->getId();
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = '100.00';
        $dto->currency = 'RUB';
        $dto->occurredAt = new \DateTimeImmutable('2026-03-01');

        return self::getContainer()->get(AddCashTransactionAction::class)($dto);
    }
}
