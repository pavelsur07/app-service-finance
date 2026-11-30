<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceSalesPlan;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceSalesPlan\Application\DTO\FillSalesPlanMonthCommand;
use App\MarketplaceSalesPlan\Application\FillSalesPlanMonthAction;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanWriter;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Symfony\Component\Clock\MockClock;

final class FillSalesPlanMonthActionTest extends IntegrationTestCase
{
    use SeedsSalesPlanListings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedListings();
    }

    public function testFillsEveryDayOfMonthAndRepeatKeepsRows(): void
    {
        $command = new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2027-02', 28, 100_000, 40_000);

        self::assertSame(28, $this->action()($command));
        self::assertSame(28, $this->action()($command));

        $rows = $this->planRows();
        self::assertCount(28, $rows);
        self::assertSame('2027-02-01', $rows[0]['plan_date']);
        self::assertSame('2027-02-28', $rows[27]['plan_date']);
        self::assertSame(28, array_sum(array_column($rows, 'sales_qty')));
        self::assertSame(2_800_000, array_sum(array_column($rows, 'sales_amount_minor')));
        self::assertSame(1_120_000, array_sum(array_column($rows, 'cost_amount_minor')));
        self::assertSame(['ozon'], array_values(array_unique(array_column($rows, 'channel'))));
    }

    public function testDaysWithZeroAfterSpreadHaveNoRows(): void
    {
        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_WB], '2026-12', 5, 150_000, 0));

        $rows = $this->planRows();
        self::assertCount(5, $rows);
        self::assertSame(['wildberries'], array_values(array_unique(array_column($rows, 'channel'))));
        self::assertSame(750_000, array_sum(array_column($rows, 'sales_amount_minor')));
    }

    public function testRefillReplacesMonthAndZeroDeletesOnlyThatMonthOfThatListing(): void
    {
        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON, self::L_WB], '2026-12', 31, 100_000, 0));
        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2027-01', 31, 100_000, 0));

        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 10, 100_000, 0));
        self::assertCount(10 + 31 + 31, $this->planRows());

        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 0, 100_000, 0));
        $rows = $this->planRows();
        self::assertCount(31 + 31, $rows);
        self::assertCount(0, array_filter(
            $rows,
            static fn (array $row): bool => self::L_OZON === $row['listing_id'] && str_starts_with($row['plan_date'], '2026-12'),
        ));
    }

    public function testForeignListingRejectsWholeBatch(): void
    {
        try {
            $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON, self::FOREIGN], '2026-12', 31, 100_000, 0));
            self::fail('Чужой листинг должен отклонить пачку.');
        } catch (InvalidSalesPlanException $exception) {
            self::assertStringContainsString('не найден', $exception->getMessage());
        }

        self::assertSame([], $this->planRows());
        self::assertSame([], $this->planRows(self::OTHER_COMPANY_ID));
    }

    public function testNegativeCheckIsUserError(): void
    {
        $this->expectException(InvalidSalesPlanException::class);
        $this->expectExceptionMessage('Средний чек');

        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 31, -1, 0));
    }

    public function testConcurrentWriteOfSameCompanyWaitsForLock(): void
    {
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->beginTransaction();
        $other->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['msp_plan:'.self::COMPANY_ID]);
        $command = new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_WB], '2026-12', 31, 100_000, 0);

        try {
            $this->connection->beginTransaction();
            $this->connection->executeStatement("SET LOCAL lock_timeout = '200ms'");
            try {
                $this->action()($command);
                self::fail('запись плана должна ждать запись той же компании в другой транзакции');
            } catch (DbalException) {
            } finally {
                $this->connection->rollBack();
            }
        } finally {
            $other->rollBack();
            $other->close();
        }

        self::assertSame(31, $this->action()($command), 'после снятия блокировки пачка записывается целиком');
    }

    public function testForgedListingIdIsUserErrorNot500(): void
    {
        $this->expectException(InvalidSalesPlanException::class);

        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON, 'abc'], '2026-12', 31, 100, 0));
    }

    public function testUnitCostDefaultsToListingCostPriceOnFirstDayOfMonth(): void
    {
        $this->seedCostPrice(self::L_OZON, '2026-01-01', '300.00');
        $this->seedCostPrice(self::L_OZON, '2026-12-01', '412.50');

        $this->action()(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON, self::L_WB], '2026-12', 31, 100_000, null));

        $costs = [];
        foreach ($this->planRows() as $row) {
            $costs[$row['listing_id']] = ($costs[$row['listing_id']] ?? 0) + $row['cost_amount_minor'];
        }
        self::assertSame(31 * 41_250, $costs[self::L_OZON]);
        self::assertSame(0, $costs[self::L_WB], 'Без себестоимости у листинга — ноль, не отказ.');
    }

    private function action(): FillSalesPlanMonthAction
    {
        $marketplace = self::getContainer()->get(MarketplaceFacade::class);

        return new FillSalesPlanMonthAction($this->connection, new SalesPlanWriter($this->connection, $marketplace, new MockClock('2026-11-30 12:00:00')), $marketplace);
    }
}
