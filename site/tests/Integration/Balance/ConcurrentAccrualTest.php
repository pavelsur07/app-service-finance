<?php

declare(strict_types=1);

namespace App\Tests\Integration\Balance;

use App\Balance\Application\ProcessAccrualAction;
use App\Balance\Facade\BalanceFacade;
use App\Company\Entity\Company;
use App\Finance\Application\Action\EnsureDefaultPLTreeAction;
use App\Finance\Entity\PLCategory;
use App\Tests\Integration\Finance\DocumentListFixturesTrait;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\DriverManager;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\Process;

/** Одну отметку взяли два воркера: второй ждёт commit первого и второй документ не создаёт. */
final class ConcurrentAccrualTest extends PostgresResetTestCase
{
    use DocumentListFixturesTrait;

    private Company $company;

    public function testSecondWorkerSeesTheCommittedPosting(): void
    {
        $this->company = $this->persistCompany(95);
        $project = $this->persistProject($this->company, 'Основной');
        $id = (string) $this->company->getId();
        $container = self::getContainer();
        $container->get(EnsureDefaultPLTreeAction::class)($id);
        $container->get(BalanceFacade::class)->seedDefaultStructure($id);
        $container->get(BalanceFacade::class)->ensureStandardChart($id);
        $salary = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'OVERHEAD_ADMIN_PAYROLL']);
        self::assertInstanceOf(PLCategory::class, $salary);
        $payroll = $this->connection->fetchOne("SELECT id FROM balance_accounts WHERE company_id=? AND code='ACC_PAYROLL'", [$id]);
        $this->connection->update('balance_books', [
            'currency' => 'RUB', 'start_date' => '2024-01-01', 'initialized' => 1,
            'cash_settings' => json_encode(['owner' => $this->company->getUser()?->getId(), 'revision' => 1, 'accrualFrom' => '2024-01-01', 'rules' => ['accrual:category:'.$salary->getId() => $payroll]], \JSON_THROW_ON_ERROR),
        ], ['company_id' => $id]);
        $source = (string) $this->persistDocument('SALARY', project: $project, operations: [[$salary, '100.00']], date: '2024-01-31')->getId();

        $name = 'accrual_'.Uuid::uuid7();
        $process = new Process([\PHP_BINARY, 'tests/Fixtures/Balance/accrual.php', $name, $id, $source], (string) $container->getParameter('kernel.project_dir'));
        $this->connection->beginTransaction();
        try {
            $container->get(ProcessAccrualAction::class)($id, $source);
            $process->start();
            self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, "ready\n")), $process->getErrorOutput());
            $deadline = microtime(true) + 8;
            do {
                usleep(20000);
                $waiting = (bool) $this->connection->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name=? AND wait_event_type='Lock'", [$name]);
            } while (!$waiting && $process->isRunning() && microtime(true) < $deadline);
            self::assertTrue($waiting, $process->getErrorOutput());
            $this->connection->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertSame([null, null], $this->connection->fetchNumeric('SELECT failure,due FROM balance_accrual_sources WHERE company_id=?', [$id]));
            self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND request_key LIKE 'accrual:%'", [$id]));
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }

    /** Правка, начатая в ту же секунду, что и прежняя отметка, обязана удержать строку очереди до своего commit. */
    public function testEditInTheSameSecondIsNotLost(): void
    {
        $this->company = $this->persistCompany(96);
        $project = $this->persistProject($this->company, 'Основной');
        $id = (string) $this->company->getId();
        self::getContainer()->get(EnsureDefaultPLTreeAction::class)($id);
        $salary = $this->em->getRepository(PLCategory::class)->findOneBy(['company' => $this->company, 'code' => 'OVERHEAD_ADMIN_PAYROLL']);
        self::assertInstanceOf(PLCategory::class, $salary);
        $source = (string) $this->persistDocument('SALARY', project: $project, operations: [[$salary, '100.00']], date: '2024-01-31')->getId();
        $writer = DriverManager::getConnection($this->connection->getParams());
        $reader = DriverManager::getConnection($this->connection->getParams());
        try {
            $writer->beginTransaction();
            $now = $writer->fetchOne('SELECT CURRENT_TIMESTAMP::timestamp(0)');
            $reader->insert('balance_accrual_sources', ['company_id' => $id, 'source_id' => $source, 'due' => $now]);
            $writer->executeStatement('UPDATE document_operations SET amount=70 WHERE document_id=?', [$source]);
            $this->expectExceptionMessage('could not obtain lock');
            $reader->fetchOne('SELECT 1 FROM balance_accrual_sources WHERE source_id=? FOR UPDATE NOWAIT', [$source]);
        } finally {
            $writer->rollBack();
            $writer->close();
            $reader->close();
        }
    }
}
