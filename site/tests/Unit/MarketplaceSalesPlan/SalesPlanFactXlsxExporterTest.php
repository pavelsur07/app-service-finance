<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactReport;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use App\MarketplaceSalesPlan\Domain\PlanFactCell;
use App\MarketplaceSalesPlan\Domain\SalesFigures;
use App\MarketplaceSalesPlan\Infrastructure\Export\SalesPlanFactXlsxExporter;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase;

final class SalesPlanFactXlsxExporterTest extends TestCase
{
    private string $file = '';

    protected function tearDown(): void
    {
        if ('' !== $this->file) {
            @unlink($this->file);
        }
    }

    public function testListingsFileRepeatsRowsAndTotalWithNumbersAsNumbers(): void
    {
        $listing = new PlanFactCell(new SalesFigures(10, 100_000, 40_000), new SalesFigures(7, 77_000, 28_000), 9, 1, 1);
        $none = new PlanFactCell(new SalesFigures(), new SalesFigures(1, 500, 0));
        $report = new SalesPlanFactReport([
            new SalesPlanFactRow('=Платье', $listing, false, listingId: 'l1', channel: 'ozon', sku: '007', supplierSku: 'P-1', size: null, withoutCost: true),
            new SalesPlanFactRow('Без листинга', $none, true, channel: 'wildberries', withoutListing: true),
        ], $listing->merge($none), $listing, 3, []);

        $rows = $this->export($report, 'listings');

        self::assertSame(['Маркетплейс', 'Артикул продавца', 'SKU', 'Размер', 'Товар', 'Пометка'], \array_slice($rows[0], 0, 6));
        self::assertSame(['Ozon', 'P-1', '007', '', '=Платье', 'нет себестоимости'], \array_slice($rows[1], 0, 6), 'тексты — текстом: ведущий ноль и «=» целы');
        self::assertSame([10, 7, -3, 70, 1000, 770, -230, 77, 100, 110, 600, 490, -110, 9, 1, 1], \array_slice($rows[1], 6), 'числа — числами');
        self::assertSame(['Wildberries', '', '', '', 'Без листинга', 'дозревает'], \array_slice($rows[2], 0, 6));
        self::assertSame('', $rows[2][9], 'план 0 — пустой процент');
        self::assertSame(['Итого', 8, 80], [$rows[3][4], $rows[3][7], $rows[3][9]], 'итог отчёта, проценты — числом');
        self::assertCount(4, $rows);
    }

    public function testDynamicsFileHasPeriodColumn(): void
    {
        $cell = new PlanFactCell(new SalesFigures(1, 100, 0), new SalesFigures());
        $rows = $this->export(new SalesPlanFactReport([new SalesPlanFactRow('01.12.2026', $cell, false, '2026-12-01', '2026-12-01', beforeFact: true)], $cell, $cell, 0, []), 'dynamics');

        self::assertSame(['Период', 'Пометка', 'Продажи план, шт'], \array_slice($rows[0], 0, 3));
        self::assertSame(['01.12.2026', 'факт неполный', 1, 0], \array_slice($rows[1], 0, 4));
        self::assertSame('Итого', $rows[2][0]);
    }

    /**
     * @return list<list<mixed>>
     */
    private function export(SalesPlanFactReport $report, string $view): array
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'rnp_');
        (new SalesPlanFactXlsxExporter())->write($report, $view, $this->file);
        $reader = new Reader();
        $reader->open($this->file);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();

        return $rows;
    }
}
