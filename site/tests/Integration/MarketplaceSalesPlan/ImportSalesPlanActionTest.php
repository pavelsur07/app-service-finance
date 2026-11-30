<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceSalesPlan;

use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceSalesPlan\Application\DTO\FillSalesPlanMonthCommand;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\FillSalesPlanMonthAction;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanWriter;
use App\MarketplaceSalesPlan\Exception\SalesPlanImportOutdatedException;
use App\MarketplaceSalesPlan\Infrastructure\Query\SalesPlanQuery;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Symfony\Component\Clock\MockClock;

final class ImportSalesPlanActionTest extends IntegrationTestCase
{
    use SeedsSalesPlanListings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedListings();
    }

    public function testPreviewWritesNothingAndApplyWritesPlan(): void
    {
        $rows = [
            new SalesPlanFileRow(2, self::L_OZON, '2026-12-01', '3', '1 990,50', '400'),
            new SalesPlanFileRow(3, strtoupper(self::L_WB), '2026-12-01', '2', '1500', '0'),
        ];

        $preview = $this->import()(self::COMPANY_ID, $rows);

        self::assertFalse($preview->applied);
        self::assertSame(2, $preview->count('new'));
        self::assertSame([], $preview->errors);
        self::assertSame([], $this->planRows());

        $result = $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);

        self::assertTrue($result->applied);
        $plan = $this->planRows();
        self::assertCount(2, $plan);
        self::assertSame([self::L_OZON, '2026-12-01', 'ozon', 3, 597_150, 120_000], array_values($plan[0]));
        self::assertSame([self::L_WB, '2026-12-01', 'wildberries', 2, 300_000, 0], array_values($plan[1]));
    }

    public function testSameFileAgainHasNoChangesAndRepeatedApplyIsNotOutdated(): void
    {
        $rows = [new SalesPlanFileRow(2, self::L_OZON, '2026-12-01', '3', '1990.50', '400')];
        $preview = $this->import()(self::COMPANY_ID, $rows);
        $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);

        $again = $this->import()(self::COMPANY_ID, $rows);
        self::assertTrue($again->isEmpty());
        self::assertSame(1, $again->unchanged);

        // Двойной клик «Применить»: план уже выполнен — это не устаревание.
        $repeat = $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);
        self::assertTrue($repeat->applied);
        self::assertCount(1, $this->planRows());
    }

    public function testChangedPlanAfterPreviewIsOutdated(): void
    {
        $rows = [new SalesPlanFileRow(2, self::L_OZON, '2026-12-01', '3', '1990.50', '400')];
        $preview = $this->import()(self::COMPANY_ID, $rows);
        $this->fill(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 31, 100_000, 0));

        $this->expectException(SalesPlanImportOutdatedException::class);

        $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);
    }

    public function testEditOfChangedCellAfterPreviewIsOutdated(): void
    {
        $this->fill(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 31, 100_000, 0));
        $rows = [new SalesPlanFileRow(2, self::L_OZON, '2026-12-01', '5', '1000', '0')];
        $preview = $this->import()(self::COMPANY_ID, $rows);
        self::assertSame(1, $preview->changes[0]['oldQty']);

        // Другой пользователь поменял ту же ячейку 1 → 2 после предпросмотра «1 → 5».
        $this->fill(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 62, 100_000, 0));

        $this->expectException(SalesPlanImportOutdatedException::class);

        $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);
    }

    public function testPriceOverLimitIsRowErrorNotImportFailure(): void
    {
        $rows = [
            new SalesPlanFileRow(2, self::L_OZON, '2026-12-01', '1', '100000000.01', '0'),
            new SalesPlanFileRow(3, self::L_OZON, '2026-12-02', '1', '100', '100000000.01'),
            new SalesPlanFileRow(4, self::L_OZON, '2026-12-03', '1', '100000000', '0'),
        ];

        $preview = $this->import()(self::COMPANY_ID, $rows);

        self::assertSame([2, 3], array_column($preview->errors, 'row'));
        self::assertSame(1, $preview->count('new'));
    }

    public function testZeroDeletesExistingDayAndEmptyQuantityLeavesItAlone(): void
    {
        $this->fill(new FillSalesPlanMonthCommand(self::COMPANY_ID, [self::L_OZON], '2026-12', 31, 100_000, 0));
        $rows = [
            new SalesPlanFileRow(2, self::L_OZON, '2026-12-01', '0', '', ''),
            new SalesPlanFileRow(3, self::L_OZON, '2026-12-02', '', '', ''),
            new SalesPlanFileRow(4, self::L_WB, '2026-12-02', '0', '', ''),
            new SalesPlanFileRow(5, self::L_OZON, '2026-12-03', '2', '1000', '0'),
        ];

        $preview = $this->import()(self::COMPANY_ID, $rows);
        self::assertSame(1, $preview->count('deleted'));
        self::assertSame(1, $preview->count('changed'));
        self::assertSame(1, $preview->unchanged, 'Ноль на пустом дне — ничего не меняет.');

        $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);
        $plan = $this->planRows();
        self::assertCount(30, $plan);
        self::assertSame('2026-12-02', $plan[0]['plan_date']);
        self::assertSame(1, $plan[0]['sales_qty']);
        self::assertSame(2, $plan[1]['sales_qty']);
    }

    public function testBadRowsAreReportedAndSkippedWhileValidRowsApply(): void
    {
        $rows = [
            new SalesPlanFileRow(2, self::FOREIGN, '2026-12-01', '1', '100', '0'),
            new SalesPlanFileRow(3, 'not-a-uuid', '2026-12-01', '1', '100', '0'),
            new SalesPlanFileRow(4, self::L_OZON, '31.12.2026', '1', '100', '0'),
            new SalesPlanFileRow(5, self::L_OZON, '2026-12-01', '1.5', '100', '0'),
            new SalesPlanFileRow(6, self::L_OZON, '2026-12-01', '1', '', '0'),
            new SalesPlanFileRow(7, self::L_OZON, '2026-12-01', '1', '100.001', '0'),
            new SalesPlanFileRow(8, self::L_OZON, '2026-12-01', '1', '100', ''),
            new SalesPlanFileRow(9, self::L_OZON, '2026-12-02', '1', '100', '0'),
            new SalesPlanFileRow(10, self::L_OZON, '2026-12-02', '5', '100', '0'),
        ];

        $preview = $this->import()(self::COMPANY_ID, $rows);

        self::assertSame([2, 3, 4, 5, 6, 7, 8, 10], array_column($preview->errors, 'row'));
        self::assertStringContainsString('строке 9', $preview->errors[7]['message']);
        self::assertSame(1, $preview->count('new'));

        $this->import()(self::COMPANY_ID, $rows, $preview->fingerprint);
        self::assertCount(1, $this->planRows());
        self::assertSame([], $this->planRows(self::OTHER_COMPANY_ID));
    }

    private function import(): ImportSalesPlanAction
    {
        return new ImportSalesPlanAction($this->connection, $this->writer(), new SalesPlanQuery($this->connection));
    }

    private function fill(FillSalesPlanMonthCommand $command): void
    {
        (new FillSalesPlanMonthAction($this->connection, $this->writer(), self::getContainer()->get(MarketplaceFacade::class)))($command);
    }

    private function writer(): SalesPlanWriter
    {
        return new SalesPlanWriter($this->connection, self::getContainer()->get(MarketplaceFacade::class), new MockClock('2026-11-30 12:00:00'));
    }
}
