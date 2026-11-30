<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceSalesPlan;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanExportRow;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxWriter;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use PHPUnit\Framework\TestCase;

final class SalesPlanFileRoundTripTest extends TestCase
{
    private const LISTING = '01936f3a-0000-7000-8000-000000000001';

    private string $base;
    private string $path;

    protected function setUp(): void
    {
        $this->base = (string) tempnam(sys_get_temp_dir(), 'msp');
        $this->path = $this->base.'.xlsx';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @unlink($this->base);
    }

    public function testWrittenFileReadsBackWithSameValues(): void
    {
        (new SalesPlanXlsxWriter())->write([
            new SalesPlanExportRow(self::LISTING, 'ozon', '=SUM(A1)', '0012345', '', 'Платье', '2026-12-01', 3, 199_050, 41_250),
            new SalesPlanExportRow(self::LISTING, 'ozon', null, '0012345', '', null, '2026-12-02', null, null, 41_250),
        ], $this->path);

        $rows = (new SalesPlanXlsxReader())->read($this->path);

        self::assertCount(2, $rows);
        self::assertSame(2, $rows[0]->rowNumber);
        self::assertSame(self::LISTING, $rows[0]->listingId);
        self::assertSame('2026-12-01', $rows[0]->date);
        self::assertSame('3', $rows[0]->qty);
        self::assertSame('1990.5', $rows[0]->check);
        self::assertSame('412.5', $rows[0]->unitCost);
        self::assertSame('', $rows[1]->qty);
        self::assertSame('', $rows[1]->check);

        $sheet = $this->sheetXml();
        self::assertStringNotContainsString('<f>', $sheet, 'Текст на «=» не должен стать формулой.');
        self::assertStringContainsString('0012345', $sheet, 'SKU сохраняет ведущие нули.');
    }

    public function testColumnsAreFoundByHeaderAndDateCellsAreAccepted(): void
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRow(Row::fromValues(['Себестоимость ед., ₽', 'Свой столбец', 'Дата', 'Продажи, шт', 'ID листинга', 'Средний чек до СПП, ₽']));
        // Дату, введённую в Excel, ячейка хранит числом с форматом даты — Reader отдаёт её как дату.
        $writer->addRow(new Row([
            Cell::fromValue('400,00'),
            Cell::fromValue('x'),
            new DateTimeCell(new \DateTimeImmutable('2026-12-05'), (new Style())->setFormat('dd.mm.yyyy')),
            Cell::fromValue(7.0),
            Cell::fromValue(' '.self::LISTING.' '),
            Cell::fromValue(1500),
        ]));
        $writer->addRow(Row::fromValues(['', '', '', '', '', '']));
        $writer->close();

        $rows = (new SalesPlanXlsxReader())->read($this->path);

        self::assertCount(1, $rows);
        self::assertSame(self::LISTING, $rows[0]->listingId);
        self::assertSame('2026-12-05', $rows[0]->date);
        self::assertSame('7', $rows[0]->qty);
        self::assertSame('1500', $rows[0]->check);
        self::assertSame('400,00', $rows[0]->unitCost);
    }

    public function testFractionsAreNotRoundedAwayAndRowNumbersMatchExcel(): void
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRow(Row::fromValues(['ID листинга', 'Дата', 'Продажи, шт', 'Средний чек до СПП, ₽', 'Себестоимость ед., ₽']));
        $writer->addRow(Row::fromValues([self::LISTING, '2026-12-01', 0.0000004, 100.0000004, 0]));
        $writer->addRow(new Row([]));
        $writer->addRow(Row::fromValues([self::LISTING, '2026-12-02', 2, 0.1 + 0.2, 12345678.91]));
        $writer->close();

        $rows = (new SalesPlanXlsxReader())->read($this->path);

        self::assertCount(2, $rows);
        self::assertNotSame('0', $rows[0]->qty, 'дробное количество не превращается в 0 (удаление дня)');
        self::assertSame('100.0000004', $rows[0]->check, 'лишние знаки цены видны проверке');
        self::assertSame(4, $rows[1]->rowNumber, 'после пустой строки номер — как в Excel');
        self::assertSame('0.3', $rows[1]->check);
        self::assertSame('12345678.91', $rows[1]->unitCost);
    }

    public function testFormulaCellsAreReadByComputedValue(): void
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRow(Row::fromValues(['ID листинга', 'Дата', 'Продажи, шт', 'Средний чек до СПП, ₽', 'Себестоимость ед., ₽']));
        $writer->addRow(new Row([Cell::fromValue(self::LISTING), Cell::fromValue('2026-12-01'), new Cell\FormulaCell('=1+2', null), new Cell\FormulaCell('=ROUND(99.995,2)', null), Cell::fromValue(0)]));
        $writer->close();
        // Excel хранит рядом с формулой вычисленное значение <v>; OpenSpout пишет только <f> — дописываем как Excel.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->path));
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $xml = str_replace(['<f>1+2</f></c>', '<f>ROUND(99.995,2)</f></c>'], ['<f>1+2</f><v>3</v></c>', '<f>ROUND(99.995,2)</f><v>100</v></c>'], $xml, $count);
        self::assertSame(2, $count);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();

        $rows = (new SalesPlanXlsxReader())->read($this->path);

        self::assertSame(['3', '100'], [$rows[0]->qty, $rows[0]->check], 'значение формулы, не её текст');
    }

    public function testMissingColumnIsRejected(): void
    {
        $writer = new Writer();
        $writer->openToFile($this->path);
        $writer->addRow(Row::fromValues(['ID листинга', 'Дата']));
        $writer->close();

        $this->expectException(InvalidSalesPlanException::class);
        $this->expectExceptionMessage('Продажи, шт');

        (new SalesPlanXlsxReader())->read($this->path);
    }

    public function testNotXlsxIsRejected(): void
    {
        file_put_contents($this->path, 'not a zip');

        $this->expectException(InvalidSalesPlanException::class);

        (new SalesPlanXlsxReader())->read($this->path);
    }

    public function testRowLimitIsEnforced(): void
    {
        (new SalesPlanXlsxWriter())->write(array_map(
            static fn (int $day): SalesPlanExportRow => new SalesPlanExportRow(self::LISTING, 'ozon', null, '1', '', null, sprintf('2026-12-%02d', $day), 1, 100, 0),
            range(1, 3),
        ), $this->path);

        $this->expectException(InvalidSalesPlanException::class);

        (new SalesPlanXlsxReader(2))->read($this->path);
    }

    private function sheetXml(): string
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($this->path));
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        return $xml;
    }
}
