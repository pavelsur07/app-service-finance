<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash;

use App\Cash\Application\Transaction\ConfirmCashAssignmentAction;
use App\Cash\Application\Transaction\PrepareCashAssignmentAction;
use App\Cash\Application\Transaction\UndoCashAssignmentAction;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Tests\Support\Cash\ControlStatement;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/** Сбой посреди записи пакета: ошибку поднимает триггер тестовой БД на N-й строке, код приложения о нём не знает. */
final class CashAssignmentAtomicityTest extends PostgresResetTestCase
{
    private ControlStatement $statement;

    protected function setUp(): void
    {
        parent::setUp();
        $this->statement = ControlStatement::seed($this->em, self::getContainer()->get(CashFacade::class), 9811);
        $this->statement->import();
    }

    protected function tearDown(): void
    {
        $this->repair();
        parent::tearDown();
    }

    #[DataProvider('confirmFailures')]
    public function testFailedConfirmChangesNothingAndCanBeRepeated(int $size, string $table, string $event, int $row): void
    {
        $ids = $this->operations($size);
        $plan = $this->prepare($ids);
        $before = $this->state();
        $key = Uuid::uuid7()->toString();
        $this->failOn($table, $event, $row);

        try {
            $this->confirm($plan, $key, $ids);
            self::fail('Сбой записи не прервал назначение.');
        } catch (DriverException $e) {
            self::assertStringContainsString('test_failure', $e->getMessage());
        }
        self::assertSame($before, $this->state());

        $this->repair();
        self::assertSame($size, $this->confirm($plan, $key, $ids)['count'], 'Тот же ключ после сбоя свободен.');
        self::assertSame($size, $this->assigned());
        self::assertSame($before['money'], $this->state()['money']);
    }

    /** @return iterable<string, array{int, string, string, int}> */
    public static function confirmFailures(): iterable
    {
        yield 'после 50 операций из 100' => [100, 'cash_transaction', 'UPDATE', 51];
        yield 'последняя из 500' => [500, 'cash_transaction', 'UPDATE', 500];
        yield 'строка разбивки' => [100, 'cash_transaction_split', 'INSERT', 51];
        yield 'аудит операции' => [100, 'audit_log', 'INSERT', 51];
        yield 'история назначения: состав' => [100, 'cash_assignment_batch_item', 'UPDATE', 100];
        yield 'история назначения: пакет' => [100, 'cash_assignment_batch', 'UPDATE', 1];
    }

    #[DataProvider('undoFailures')]
    public function testFailedUndoKeepsTheWholeBatchAssigned(string $table, string $event, int $row): void
    {
        $ids = $this->operations(100);
        $initial = $this->state();
        $plan = $this->prepare($ids);
        $this->confirm($plan, Uuid::uuid7()->toString(), $ids);
        $before = $this->state();
        $this->failOn($table, $event, $row);

        try {
            $this->undo($plan);
            self::fail('Сбой записи не прервал отмену.');
        } catch (DriverException $e) {
            self::assertStringContainsString('test_failure', $e->getMessage());
        }
        self::assertSame($before, $this->state());
        self::assertSame(100, $this->assigned());

        $this->repair();
        self::assertTrue($this->undo($plan)['undone']);
        self::assertSame(0, $this->assigned());
        self::assertSame([$initial['money'], $initial['categories']], [$this->state()['money'], $this->state()['categories']]);
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function undoFailures(): iterable
    {
        yield 'середина пакета' => ['cash_transaction', 'UPDATE', 51];
        yield 'последняя строка разбивки' => ['cash_transaction_split', 'DELETE', 100];
        yield 'аудит операции' => ['audit_log', 'INSERT', 51];
        yield 'отметка об отмене' => ['cash_assignment_batch', 'UPDATE', 1];
    }

    private function failOn(string $table, string $event, int $row): void
    {
        $this->connection->executeStatement('CREATE SEQUENCE test_failure_no');
        $this->connection->executeStatement(sprintf(
            "CREATE FUNCTION test_failure() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN IF nextval(''test_failure_no'') = %d THEN RAISE EXCEPTION ''test_failure''; END IF; RETURN COALESCE(NEW, OLD); END'",
            $row,
        ));
        $this->connection->executeStatement(sprintf('CREATE TRIGGER test_failure BEFORE %s ON %s FOR EACH ROW EXECUTE FUNCTION test_failure()', $event, $table));
    }

    /** Убирает сбой; EntityManager после исключения закрыт — сценарий продолжает новый. */
    private function repair(): void
    {
        $this->connection->executeStatement('DROP FUNCTION IF EXISTS test_failure() CASCADE');
        $this->connection->executeStatement('DROP SEQUENCE IF EXISTS test_failure_no');
        self::getContainer()->get('doctrine')->resetManager();
    }

    /** @return list<string> */
    private function operations(int $size): array
    {
        $this->connection->executeStatement(
            "INSERT INTO cash_transaction (id, company_id, money_account_id, direction, amount, currency, occurred_at, booked_at, description, is_transfer, raw_data, allocated_amount, created_at, updated_at, has_violated_document, imported_description_overridden)
             SELECT gen_random_uuid(), ?, ?, 'OUTFLOW', 10, 'RUB', CURRENT_DATE, CURRENT_DATE, 'Реклама ' || n, false, '{}', 0, now(), now(), false, false FROM generate_series(1, ".$size.') n',
            [$this->statement->company->getId(), $this->statement->account->getId()],
        );
        $this->em->clear();
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn("SELECT id FROM cash_transaction WHERE company_id = ? AND description LIKE 'Реклама %'", [$this->statement->company->getId()]);

        return $ids;
    }

    /** @return array<string, string> отпечатки всего, что пакет мог задеть */
    private function state(): array
    {
        $state = [];
        foreach ([
            'money' => 'SELECT id, occurred_at, money_account_id, currency, amount, direction, description, counterparty_id, project_direction_id, responsibility_center_id, vat_amount, allocated_amount, deleted_at FROM cash_transaction',
            'categories' => 'SELECT t.id, t.cashflow_category_id, s.cashflow_category_id AS split, s.amount, s.source FROM cash_transaction t LEFT JOIN cash_transaction_split s ON s.cash_transaction_id = t.id',
            'balances' => 'SELECT money_account_id, date, opening_balance, inflow, outflow, closing_balance FROM money_account_daily_balance',
            'batches' => 'SELECT id, confirm_key, confirmed_no, confirmed_at, undone_at FROM cash_assignment_batch',
            'items' => 'SELECT batch_id, transaction_id, previous::text, after_fingerprint FROM cash_assignment_batch_item',
            'audit' => 'SELECT id FROM audit_log',
        ] as $name => $sql) {
            $state[$name] = (string) $this->connection->fetchOne("SELECT COUNT(*) || ':' || COALESCE(md5(string_agg(r::text, ',' ORDER BY r::text)), '') FROM (".$sql.') r');
        }

        return $state;
    }

    private function assigned(): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM cash_transaction t JOIN cash_transaction_split s ON s.cash_transaction_id = t.id AND s.cashflow_category_id = t.cashflow_category_id WHERE t.description LIKE 'Реклама %' AND s.source = 'manual'",
        );
    }

    /** @param list<string> $ids */
    private function prepare(array $ids): string
    {
        return (self::getContainer()->get(PrepareCashAssignmentAction::class))($this->company(), $this->actor(), (string) $this->statement->categories['ads']->getId(), $ids)['id'];
    }

    /**
     * @param list<string> $ids
     *
     * @return array{count: int, undone: bool, ...}
     */
    private function confirm(string $plan, string $key, array $ids): array
    {
        return (self::getContainer()->get(ConfirmCashAssignmentAction::class))($this->company(), $this->actor(), $plan, $key, $ids);
    }

    /** @return array{count: int, undone: bool, ...} */
    private function undo(string $plan): array
    {
        return (self::getContainer()->get(UndoCashAssignmentAction::class))($this->company(), $this->actor(), $plan);
    }

    private function actor(): string
    {
        return (string) $this->statement->owner->getId();
    }

    private function company(): Company
    {
        return $this->em->find(Company::class, $this->statement->company->getId()) ?? throw new \LogicException('Нет компании.');
    }
}
