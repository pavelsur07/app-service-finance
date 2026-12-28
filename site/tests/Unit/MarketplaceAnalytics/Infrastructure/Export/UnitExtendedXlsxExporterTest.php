<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceAnalytics\Infrastructure\Export;

use App\MarketplaceAnalytics\Infrastructure\Export\UnitExtendedExportRequest;
use App\MarketplaceAnalytics\Infrastructure\Export\UnitExtendedXlsxExporter;
use App\MarketplaceAnalytics\Infrastructure\Query\UnitExtendedQuery;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\TestCase;

final class UnitExtendedXlsxExporterTest extends TestCase
{
    private const COMPANY_ID = '11111111-1111-1111-1111-111111111111';

    private ?string $tempFile = null;

    protected function tearDown(): void
    {
        if (null !== $this->tempFile && file_exists($this->tempFile)) {
            unlink($this->tempFile);
        }

        $this->tempFile = null;
    }

    public function testExportWritesAllRowsAndTotals(): void
    {
        $items = [
            [
                'listingId' => 'l-1',
                'title' => 'Товар А',
                'sku' => 'SKU-A',
                'abcRevenue' => 'A',
                'abcProfit' => 'A',
                'sellerArticle' => 'ART-A',
                'marketplace' => 'ozon',
                'revenue' => 1000.0,
                'quantity' => 5,
                'averageCheckRub' => 237.5,
                'returnsTotal' => 50.0,
                'returnsQuantity' => 1,
                'costPriceTotal' => 400.0,
                'costPriceUnit' => 80.0,
                'stockQty' => 10.5,
                'stockCapitalRub' => 840.0,
                'commission' => 100.0,
                'commissionAverageRub' => 25.0,
                'adSpend' => 80.0,
                'cacRub' => 20.0,
                'drrPercent' => 8.0,
                'logistics' => 50.0,
                'otherCosts' => 20.0,
                'totalCosts' => 170.0,
                'profit' => 380.0,
                'marginPercent' => 38.0,
                'roiPercent' => 95.0,
                'otherCostsBreakdown' => [],
                'allCostsBreakdown' => [],
            ],
            [
                'listingId' => 'l-2',
                'title' => 'Товар Б',
                'sku' => 'SKU-B',
                'abcRevenue' => 'B',
                'abcProfit' => 'B',
                'sellerArticle' => 'ART-B',
                'marketplace' => 'ozon',
                'revenue' => 500.0,
                'quantity' => 2,
                'averageCheckRub' => 250.0,
                'returnsTotal' => 0.0,
                'returnsQuantity' => 0,
                'revenueWithSpp' => 420.0,
                'vat' => 20.0,
                'costPriceTotal' => 200.0,
                'costPriceUnit' => 100.0,
                'stockQty' => 2.0,
                'stockCapitalRub' => 200.0,
                'commission' => 60.0,
                'commissionAverageRub' => 30.0,
                'adSpend' => 40.0,
                'cacRub' => 20.0,
                'drrPercent' => 8.0,
                'logistics' => 30.0,
                'otherCosts' => 10.0,
                'totalCosts' => 100.0,
                'profit' => 200.0,
                'marginPercent' => 40.0,
                'roiPercent' => 100.0,
                'otherCostsBreakdown' => [],
                'allCostsBreakdown' => [],
            ],
            [
                'listingId' => 'l-3',
                'title' => 'Товар В',
                'sku' => 'SKU-C',
                'abcRevenue' => 'C',
                'abcProfit' => 'D',
                'sellerArticle' => '',
                'marketplace' => 'wildberries',
                'revenue' => 0.0,
                'quantity' => 0,
                'averageCheckRub' => null,
                'returnsTotal' => 0.0,
                'returnsQuantity' => 0,
                'revenueWithSpp' => null,
                'vat' => null,
                'costPriceTotal' => 0.0,
                'costPriceUnit' => null,
                'stockQty' => null,
                'stockCapitalRub' => null,
                'commission' => 0.0,
                'commissionAverageRub' => null,
                'adSpend' => 0.0,
                'cacRub' => null,
                'drrPercent' => null,
                'logistics' => 0.0,
                'otherCosts' => 0.0,
                'totalCosts' => 0.0,
                'profit' => 0.0,
                'marginPercent' => null,
                'roiPercent' => null,
                'otherCostsBreakdown' => [],
                'allCostsBreakdown' => [],
            ],
        ];

        $totals = [
            'revenue' => 1500.0,
            'quantity' => 7,
            'averageCheckRub' => 241.67,
            'returnsTotal' => 50.0,
            'returnsQuantity' => 1,
            'revenueWithSpp' => 1050.0,
            'vat' => 50.0,
            'sppMissingRows' => 3,
            'vatMissingRows' => 2,
            'costPriceTotal' => 600.0,
            'commission' => 160.0,
            'commissionAverageRub' => 26.67,
            'adSpend' => 120.0,
            'cacRub' => 20.0,
            'drrPercent' => 8.0,
            'logistics' => 80.0,
            'otherCosts' => 30.0,
            'totalCosts' => 270.0,
            'profit' => 580.0,
            'marginPercent' => 38.7,
            'roiPercent' => 96.7,
        ];

        $exporter = new UnitExtendedXlsxExporter($this->queryReturning($items, $totals));
        $request = new UnitExtendedExportRequest(
            companyId: self::COMPANY_ID,
            marketplace: 'ozon',
            periodFrom: '2026-01-01',
            periodTo: '2026-01-31',
        );

        $this->tempFile = tempnam(sys_get_temp_dir(), 'unit_extended_').'.xlsx';

        $exporter->export($request, $this->tempFile);

        self::assertFileExists($this->tempFile);
        self::assertGreaterThan(0, filesize($this->tempFile));

        $rows = $this->readXlsxRows($this->tempFile);

        self::assertGreaterThanOrEqual(6, count($rows), 'Expected meta + empty + header + 3 data + totals');

        $headerRowIndex = null;
        foreach ($rows as $index => $row) {
            if (in_array('SKU', $row, true)) {
                $headerRowIndex = $index;

                break;
            }
        }

        self::assertNotNull($headerRowIndex, 'Header row with "SKU" not found');
        $header = $rows[$headerRowIndex];
        self::assertContains('Наименование', $header);
        self::assertContains('ROI %', $header);
        $costUnitColumnIndex = array_search('Себест. ед.', $header, true);
        $stockQtyColumnIndex = array_search('Ост. шт.', $header, true);
        $stockCapitalColumnIndex = array_search('Остаток на МП FBO/FBS/RFBS', $header, true);
        $commissionColumnIndex = array_search('Комиссия', $header, true);
        $commissionAverageColumnIndex = array_search('Ком. сред.', $header, true);
        $adSpendColumnIndex = array_search('РР', $header, true);
        $cacColumnIndex = array_search('CAC,р', $header, true);
        $drrColumnIndex = array_search('ДРР(п) %', $header, true);
        self::assertSame($costUnitColumnIndex + 1, $stockQtyColumnIndex);
        self::assertSame($stockQtyColumnIndex + 1, $stockCapitalColumnIndex);
        self::assertSame($commissionColumnIndex + 1, $commissionAverageColumnIndex);
        self::assertSame($commissionAverageColumnIndex + 1, $adSpendColumnIndex);
        self::assertSame($adSpendColumnIndex + 1, $cacColumnIndex);
        self::assertSame($cacColumnIndex + 1, $drrColumnIndex);

        $skuColumnIndex = array_search('SKU', $header, true);
        $titleColumnIndex = array_search('Наименование', $header, true);
        $articleColumnIndex = array_search('Артикул', $header, true);
        $marketplaceColumnIndex = array_search('Маркетплейс', $header, true);
        $revenueColumnIndex = array_search('Выручка', $header, true);

        self::assertNotFalse($skuColumnIndex);
        self::assertNotFalse($titleColumnIndex);
        self::assertNotFalse($articleColumnIndex);
        self::assertNotFalse($marketplaceColumnIndex);
        self::assertNotFalse($revenueColumnIndex);

        self::assertSame($titleColumnIndex + 1, $articleColumnIndex, '"Артикул" должен быть сразу после "Наименование"');
        self::assertLessThan($revenueColumnIndex, $articleColumnIndex, '"Артикул" должен быть перед "Выручка"');

        $dataRows = array_slice($rows, $headerRowIndex + 1, 3);
        self::assertCount(3, $dataRows, 'Expected exactly 3 data rows');

        // «Кол-во» встречается дважды: проданные единицы после «Выручка» и
        // возвращённые единицы сразу после «Возвраты».
        $returnsTotalColumnIndex = array_search('Возвраты', $header, true);
        self::assertNotFalse($returnsTotalColumnIndex);
        $returnsQuantityColumnIndex = $returnsTotalColumnIndex + 1;
        self::assertSame('Кол-во', $header[$returnsQuantityColumnIndex] ?? null, '"Кол-во" возвратов должно идти сразу после "Возвраты"');
        self::assertSame('Кол-во', $header[$revenueColumnIndex + 1] ?? null, '"Кол-во" продаж остаётся сразу после "Выручка"');
        $tagsColumnIndex = array_search('Теги', $header, true);
        self::assertNotFalse($tagsColumnIndex);
        $abcRevenueColumnIndex = $tagsColumnIndex + 1;
        $abcProfitColumnIndex = $tagsColumnIndex + 2;
        self::assertSame('ABC выр.', $header[$abcRevenueColumnIndex] ?? null);
        self::assertSame('ABC приб.', $header[$abcProfitColumnIndex] ?? null);
        self::assertSame($abcProfitColumnIndex + 1, $revenueColumnIndex);
        self::assertSame('A', (string) ($dataRows[0][$abcRevenueColumnIndex] ?? ''));
        self::assertSame('C', (string) ($dataRows[2][$abcRevenueColumnIndex] ?? ''));
        self::assertSame('D', (string) ($dataRows[2][$abcProfitColumnIndex] ?? ''));
        // Класс — свойство листинга, в итоге его нет.
        self::assertSame('', (string) ($rows[$headerRowIndex + 4][$abcRevenueColumnIndex] ?? ''));
        self::assertSame('', (string) ($rows[$headerRowIndex + 4][$abcProfitColumnIndex] ?? ''));
        $averageCheckColumnIndex = $revenueColumnIndex + 2;
        self::assertSame('Сред. чек', $header[$averageCheckColumnIndex] ?? null, '"Сред. чек" идёт сразу после "Кол-во" продаж');
        self::assertSame($averageCheckColumnIndex + 1, $returnsTotalColumnIndex);
        self::assertSame('237.5', (string) ($dataRows[0][$averageCheckColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$averageCheckColumnIndex] ?? ''), 'Нет нетто-продаж — пустая ячейка, не ноль');
        self::assertSame('241.67', (string) ($rows[$headerRowIndex + 4][$averageCheckColumnIndex] ?? ''));
        self::assertSame('1', (string) ($dataRows[0][$returnsQuantityColumnIndex] ?? ''));
        self::assertSame('0', (string) ($dataRows[1][$returnsQuantityColumnIndex] ?? ''));
        self::assertSame('1', (string) ($rows[$headerRowIndex + 4][$returnsQuantityColumnIndex] ?? ''));

        $skus = array_map(static fn (array $row): string => (string) ($row[0] ?? ''), $dataRows);
        self::assertSame(['SKU-A', 'SKU-B', 'SKU-C'], $skus);
        self::assertSame('ART-A', (string) ($dataRows[0][$articleColumnIndex] ?? ''));
        self::assertSame('ART-B', (string) ($dataRows[1][$articleColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$articleColumnIndex] ?? ''));
        self::assertSame('25', (string) ($dataRows[0][$commissionAverageColumnIndex] ?? ''));
        self::assertSame('20', (string) ($dataRows[0][$cacColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$commissionAverageColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$cacColumnIndex] ?? ''));
        // Неизвестный остаток выгружается пустой ячейкой, а не нулём: ноль в выгрузке
        // читался бы как утверждение «на складе ничего нет».
        self::assertSame('10.5', (string) ($dataRows[0][$stockQtyColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$stockQtyColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$stockCapitalColumnIndex] ?? ''));
        self::assertSame('80', (string) ($dataRows[0][$costUnitColumnIndex] ?? ''));
        self::assertSame('', (string) ($dataRows[2][$costUnitColumnIndex] ?? ''));

        $totalsRow = $rows[$headerRowIndex + 4];
        self::assertSame('ИТОГО', (string) $totalsRow[0]);
        self::assertSame('26.67', (string) ($totalsRow[$commissionAverageColumnIndex] ?? ''));
        self::assertSame('20', (string) ($totalsRow[$cacColumnIndex] ?? ''));

        $sppColumnIndex = $returnsQuantityColumnIndex + 1;
        self::assertSame(['Выручка с СПП', 'НДС'], array_slice($header, $sppColumnIndex, 2));
        self::assertSame(['420', '20'], array_map('strval', array_slice($dataRows[1], $sppColumnIndex, 2)));
        self::assertSame(['', ''], array_map('strval', array_slice($dataRows[2], $sppColumnIndex, 2)), 'Нет цены с СПП — пусто, не ноль');
        self::assertSame(['1050', '50'], array_map('strval', array_slice($totalsRow, $sppColumnIndex, 2)));
        self::assertStringContainsString('Операций без цены с СПП: 3 — выручка с СПП, НДС и прибыль рассчитаны по неполным данным', (string) $rows[0][0]);
    }

    public function testExportWritesTagNamesInDedicatedColumn(): void
    {
        $items = [
            [
                'listingId' => 'l-1',
                'title' => 'Товар А',
                'sku' => 'SKU-A',
                'sellerArticle' => 'ART-A',
                'marketplace' => 'ozon',
                'tags' => [
                    ['id' => '22222222-2222-2222-2222-222222222222', 'name' => 'Хит'],
                    ['id' => '33333333-3333-3333-3333-333333333333', 'name' => 'Зима'],
                ],
                'revenue' => 1000.0,
                'quantity' => 5,
                'profit' => 380.0,
            ],
            [
                'listingId' => 'l-2',
                'title' => 'Товар Б',
                'sku' => 'SKU-B',
                'sellerArticle' => 'ART-B',
                'marketplace' => 'ozon',
                'tags' => [],
                'revenue' => 500.0,
                'quantity' => 2,
                'profit' => 200.0,
            ],
        ];

        $totals = [
            'revenue' => 1500.0,
            'quantity' => 7,
            'profit' => 580.0,
        ];

        $exporter = new UnitExtendedXlsxExporter($this->queryReturning($items, $totals));
        $request = new UnitExtendedExportRequest(
            companyId: self::COMPANY_ID,
            marketplace: 'ozon',
            periodFrom: '2026-01-01',
            periodTo: '2026-01-31',
        );

        $this->tempFile = tempnam(sys_get_temp_dir(), 'unit_extended_tags_').'.xlsx';

        $exporter->export($request, $this->tempFile);

        $rows = $this->readXlsxRows($this->tempFile);

        $headerRowIndex = null;
        foreach ($rows as $index => $row) {
            if (in_array('SKU', $row, true)) {
                $headerRowIndex = $index;

                break;
            }
        }

        self::assertNotNull($headerRowIndex, 'Header row with "SKU" not found');
        $header = $rows[$headerRowIndex];

        $tagsColumnIndex = array_search('Теги', $header, true);
        $marketplaceColumnIndex = array_search('Маркетплейс', $header, true);
        $revenueColumnIndex = array_search('Выручка', $header, true);

        self::assertNotFalse($tagsColumnIndex, 'В выгрузке нет колонки "Теги"');
        self::assertNotFalse($marketplaceColumnIndex);
        self::assertNotFalse($revenueColumnIndex);
        self::assertSame(
            $marketplaceColumnIndex + 1,
            $tagsColumnIndex,
            '"Теги" должны идти сразу после "Маркетплейс" — так же, как в таблице отчёта теги стоят сразу после блока идентификации',
        );
        self::assertLessThan($revenueColumnIndex, $tagsColumnIndex, '"Теги" должны быть перед метриками');

        $dataRows = array_slice($rows, $headerRowIndex + 1, 2);
        self::assertCount(2, $dataRows, 'Expected exactly 2 data rows');

        self::assertSame('Хит, Зима', (string) ($dataRows[0][$tagsColumnIndex] ?? ''));
        // Листинг без тегов — пустая ячейка, а не строка "0" или прочерк:
        // пустое значение фильтруется в Excel как «Пустые».
        self::assertSame('', (string) ($dataRows[1][$tagsColumnIndex] ?? ''));

        $totalsRow = $rows[$headerRowIndex + 3];
        self::assertSame('ИТОГО', (string) $totalsRow[0]);
        self::assertSame('', (string) ($totalsRow[$tagsColumnIndex] ?? ''), 'Теги не суммируются — в строке ИТОГО ячейка пустая');
    }

    public function testManagementColumnsInRowsAndTotals(): void
    {
        $item = ['sku' => 'A', 'buyoutExpense' => 157.25, 'costPriceSold' => 900.5, 'costPriceReturns' => 300.25, 'buyoutCostPrice' => 600.25, 'buyoutPayment' => 800.5, 'buyoutAcquiring' => 10.25, 'buyoutVat' => 38.1];
        $exporter = new UnitExtendedXlsxExporter($this->queryReturning([$item], $item));
        $this->tempFile = tempnam(sys_get_temp_dir(), 'unit_buyout_');
        $exporter->export(new UnitExtendedExportRequest(self::COMPANY_ID, 'ozon', '2026-01-01', '2026-01-31', selfBuyouts: true), $this->tempFile);
        $rows = $this->readXlsxRows($this->tempFile);
        $headers = array_values(array_filter($rows, static fn (array $row): bool => in_array('SKU', $row, true)));
        $index = array_search('Расходы на самовыкупы', $headers[0], true);
        self::assertNotFalse($index);
        self::assertSame(['157.25', '157.25'], array_column(array_slice($rows, -2), $index));
        foreach (['Себестоимость продаж' => '900.5', 'Возврат себестоимости: возвраты' => '300.25', 'Возврат себестоимости: самовыкупы' => '600.25', 'Оплата за товар (справочно)' => '800.5', 'Эквайринг самовыкупов (справочно)' => '10.25', 'НДС самовыкупов (справочно)' => '38.1'] as $header => $value) {
            $index = array_search($header, $headers[0], true);
            self::assertNotFalse($index, $header);
            self::assertSame([$value, $value], array_column(array_slice($rows, -2), $index), $header);
        }
    }

    public function testUnallocatedRowGoesRightBeforeTotals(): void
    {
        $items = [[
            'listingId' => 'l-1',
            'title' => 'Товар А',
            'sku' => 'SKU-A',
            'marketplace' => 'ozon',
            'tags' => [],
            'revenue' => 1000.0,
            'otherCosts' => 10.0,
            'profit' => 990.0,
        ]];
        $unallocated = ['commission' => 0.0, 'logistics' => 0.0, 'otherCosts' => 20.0, 'adSpend' => 280.0, 'totalCosts' => 300.0, 'profit' => -300.0];
        $totals = ['revenue' => 1000.0, 'otherCosts' => 30.0, 'adSpend' => 280.0, 'profit' => 690.0];

        $exporter = new UnitExtendedXlsxExporter($this->queryReturning($items, $totals, $unallocated));
        $this->tempFile = tempnam(sys_get_temp_dir(), 'unit_extended_unalloc_').'.xlsx';
        $exporter->export(new UnitExtendedExportRequest(
            companyId: self::COMPANY_ID,
            marketplace: 'ozon',
            periodFrom: '2026-01-01',
            periodTo: '2026-01-31',
        ), $this->tempFile);

        $rows = $this->readXlsxRows($this->tempFile);
        $headerRowIndex = null;
        foreach ($rows as $index => $row) {
            if (in_array('SKU', $row, true)) {
                $headerRowIndex = $index;

                break;
            }
        }
        self::assertNotNull($headerRowIndex);
        $header = $rows[$headerRowIndex];
        $otherIndex = array_search('Прочие затраты', $header, true);
        $adsIndex = array_search('РР', $header, true);
        $revenueIndex = array_search('Выручка', $header, true);
        self::assertNotFalse($otherIndex);
        self::assertNotFalse($adsIndex);
        self::assertNotFalse($revenueIndex);

        $unallocatedRow = $rows[$headerRowIndex + 2];
        self::assertSame('Не распределено по товарам', $unallocatedRow[0]);
        self::assertSame('20', $unallocatedRow[$otherIndex]);
        self::assertSame('280', $unallocatedRow[$adsIndex]);
        // Выручки у строки нет — пустая ячейка, а не ноль.
        self::assertSame('', $unallocatedRow[$revenueIndex] ?? '');
        self::assertSame('ИТОГО', $rows[$headerRowIndex + 3][0]);
        self::assertSame('280', $rows[$headerRowIndex + 3][$adsIndex]);
    }

    /**
     * Мок Query держим в одном месте: UnitExtendedQuery — final, и каждый вызов
     * createMock() даёт PHPStan-ошибку, вынесенную в baseline поштучно.
     *
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $totals
     * @param array<string, mixed>|null $unallocated
     */
    private function queryReturning(array $items, array $totals, ?array $unallocated = null): UnitExtendedQuery
    {
        $query = $this->createMock(UnitExtendedQuery::class);
        $query
            ->expects(self::once())
            ->method('execute')
            ->with(self::COMPANY_ID, 'ozon', '2026-01-01', '2026-01-31', \PHP_INT_MAX)
            ->willReturn(['items' => $items, 'totals' => $totals, 'unallocated' => $unallocated]);

        return $query;
    }

    /**
     * @return list<list<string>>
     */
    private function readXlsxRows(string $path): array
    {
        $reader = new Reader();
        $reader->open($path);

        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $cells = array_map(
                    static fn ($cell): string => (string) $cell->getValue(),
                    $row->getCells(),
                );
                $rows[] = $cells;
            }

            break;
        }

        $reader->close();

        return $rows;
    }
}
