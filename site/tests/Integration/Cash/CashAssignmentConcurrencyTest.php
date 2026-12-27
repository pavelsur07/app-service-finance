<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Application\Transaction\ConfirmCashAssignmentAction;
use App\Cash\Application\Transaction\PrepareCashAssignmentAction;
use App\Cash\Application\Transaction\UndoCashAssignmentAction;
use App\Cash\Exception\CashAssignmentConflictException;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Ramsey\Uuid\Uuid;

final class CashAssignmentConcurrencyTest extends PostgresResetTestCase
{
    private Connection $other;
    private ControlStatement $statement;
    private string $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statement = ControlStatement::seed($this->em, self::getContainer()->get(CashFacade::class), 9801);
        $this->statement->import();
        $this->actor = (string) $this->statement->owner->getId();
        $this->other = DriverManager::getConnection($this->connection->getParams());
    }

    protected function tearDown(): void
    {
        $this->other->close();
        parent::tearDown();
    }

    public function testConfirmWaitsForTheCompanyLock(): void
    {
        $this->assertWaits(fn () => $this->other->executeQuery('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))', ['cash_category_review', $this->statement->company->getId()]));
    }

    public function testConfirmWaitsForARowEditedByAColleague(): void
    {
        $this->assertWaits(fn () => $this->other->executeStatement("UPDATE cash_transaction SET description = 'Правка' WHERE id = ?", [$this->statement->id('04')]));
    }

    public function testConfirmSeesTheColleaguesCommitDespiteStaleMemory(): void
    {
        $ids = [$this->statement->id('03'), $this->statement->id('04')];
        $plan = $this->prepare($ids);
        // Операции уже в памяти EntityManager; коллега успел сохранить статью.
        $this->other->executeStatement('UPDATE cash_transaction SET cashflow_category_id = ? WHERE id = ?', [$this->statement->categories['cloud']->getId(), $ids[1]]);

        try {
            $this->confirm($plan, $ids);
            self::fail('Пакет применён поверх чужой правки.');
        } catch (CashAssignmentConflictException $e) {
            self::assertSame([$ids[1]], array_keys($e->fields()));
        }
        self::assertSame(1, (int) $this->other->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE company_id = ? AND cashflow_category_id IS NOT NULL', [$this->statement->company->getId()]));
    }

    public function testFullPackageOfFiveHundredIsAtomicAndReversible(): void
    {
        $this->connection->executeStatement(
            "INSERT INTO cash_transaction (id, company_id, money_account_id, direction, amount, currency, occurred_at, booked_at, description, is_transfer, raw_data, allocated_amount, created_at, updated_at, has_violated_document, imported_description_overridden)
             SELECT gen_random_uuid(), ?, ?, 'OUTFLOW', 10, 'RUB', CURRENT_DATE, CURRENT_DATE, 'Реклама ' || n, false, '{}', 0, now(), now(), false, false FROM generate_series(1, 500) n",
            [$this->statement->company->getId(), $this->statement->account->getId()],
        );
        $this->em->clear();
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn("SELECT id FROM cash_transaction WHERE company_id = ? AND description LIKE 'Реклама %'", [$this->statement->company->getId()]);
        $started = microtime(true);
        $plan = $this->prepare($ids);
        self::assertSame('5000.00', $this->preparedTotal);
        $batch = $this->confirm($plan, $ids);
        $assigned = 'SELECT COUNT(*) FROM cash_transaction t JOIN cash_transaction_split s ON s.cash_transaction_id = t.id WHERE t.company_id = ?';
        self::assertSame(500, $batch['count']);
        self::assertSame(500, (int) $this->other->fetchOne($assigned, [$this->statement->company->getId()]));
        (self::getContainer()->get(UndoCashAssignmentAction::class))($this->company(), $this->actor, $plan);
        self::assertSame(0, (int) $this->other->fetchOne($assigned, [$this->statement->company->getId()]));
        self::assertLessThan(20.0, microtime(true) - $started);
    }

    private string $preparedTotal = '';

    private function assertWaits(callable $hold): void
    {
        $ids = [$this->statement->id('03'), $this->statement->id('04')];
        $plan = $this->prepare($ids);
        $this->other->beginTransaction();
        $hold();
        $this->connection->executeStatement("SET lock_timeout = '200ms'");
        try {
            $this->confirm($plan, $ids);
            self::fail('Подтверждение не дождалось блокировки.');
        } catch (DriverException $e) {
            self::assertSame('55P03', $e->getSQLState());
        } finally {
            $this->other->rollBack();
            $this->connection->executeStatement('RESET lock_timeout');
        }
        self::assertSame(0, (int) $this->other->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE company_id = ? AND cashflow_category_id IS NOT NULL', [$this->statement->company->getId()]));
    }

    /** @param list<string> $ids */
    private function prepare(array $ids): string
    {
        $plan = (self::getContainer()->get(PrepareCashAssignmentAction::class))($this->company(), $this->actor, (string) $this->statement->categories['ads']->getId(), $ids);
        $this->preparedTotal = $plan['totals'][0]['amount'];

        return $plan['id'];
    }

    /**
     * @param list<string> $ids
     *
     * @return array{id: string, category: array{id: string, name: string}, count: int, totals: list<array{currency: string, direction: string, count: int, amount: string}>, undone: bool}
     */
    private function confirm(string $plan, array $ids): array
    {
        return (self::getContainer()->get(ConfirmCashAssignmentAction::class))($this->company(), $this->actor, $plan, Uuid::uuid7()->toString(), $ids);
    }

    private function company(): Company
    {
        return $this->em->find(Company::class, $this->statement->company->getId()) ?? throw new \LogicException('Нет компании.');
    }
}
