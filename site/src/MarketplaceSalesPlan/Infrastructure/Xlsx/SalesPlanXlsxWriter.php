<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Infrastructure\Xlsx;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanExportRow;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Файл плана «листинг × день»: лист «План» читает обратно SalesPlanXlsxReader. Тексты — текстовыми
 * ячейками (SKU не теряет ведущие нули, название на «=» не становится формулой), количество и рубли —
 * числами, чтобы их можно было считать в таблице.
 */
final readonly class SalesPlanXlsxWriter
{
    /** Колонки, которые читаются при загрузке; ключ — поле SalesPlanFileRow. */
    public const array KEY_HEADERS = [
        'listingId' => 'ID листинга',
        'date' => 'Дата',
        'qty' => 'Продажи, шт',
        'check' => 'Средний чек до СПП, ₽',
        'unitCost' => 'Себестоимость ед., ₽',
    ];

    private const array INSTRUCTION = [
        'Строка — план листинга на день заказа. Заполните «Продажи, шт», «Средний чек до СПП, ₽» и «Себестоимость ед., ₽» и загрузите файл на вкладке «План».',
        '«ID листинга» и «Дата» не меняйте: по ним строка находит ячейку плана. Остальные колонки — для удобства, при загрузке не читаются.',
        'Пустая ячейка «Продажи, шт» ничего не меняет. 0 — удалить план этого дня.',
        'Строки можно удалять: дни, которых нет в файле, не меняются.',
        'Перед записью показывается предпросмотр: что добавится, изменится, удалится и какие строки с ошибками.',
    ];

    /**
     * @param iterable<SalesPlanExportRow> $rows
     */
    public function write(iterable $rows, string $outputPath): void
    {
        $options = new Options();
        $options->setColumnWidth(38, 1);
        $options->setColumnWidth(13, 2, 5, 7, 8);
        $options->setColumnWidth(18, 3, 4, 9, 10);
        $options->setColumnWidth(45, 6);
        $writer = new Writer($options);
        $writer->openToFile($outputPath);
        try {
            $this->startSheet($writer, 'План', ['ID листинга', 'Маркетплейс', 'Артикул продавца', 'SKU', 'Размер', 'Название', ...array_slice(array_values(self::KEY_HEADERS), 1)]);
            foreach ($rows as $row) {
                $writer->addRow(new Row([
                    self::text($row->listingId),
                    self::text($row->marketplace),
                    self::text($row->supplierSku ?? ''),
                    self::text($row->marketplaceSku),
                    self::text($row->size),
                    self::text($row->name ?? ''),
                    self::text($row->date),
                    null === $row->qty ? new EmptyCell(null, null) : new NumericCell($row->qty, null),
                    self::rubles($row->checkMinor),
                    self::rubles($row->unitCostMinor),
                ]));
            }
            $writer->addNewSheetAndMakeItCurrent();
            $this->startSheet($writer, 'Инструкция', ['Как пользоваться']);
            foreach (self::INSTRUCTION as $line) {
                $writer->addRow(new Row([self::text($line)]));
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * @param list<string> $headers
     */
    private function startSheet(Writer $writer, string $name, array $headers): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setName($name);
        $sheet->setSheetView((new SheetView())->setFreezeRow(2));
        $writer->addRow(new Row(array_map(self::text(...), $headers), (new Style())->setFontBold()));
    }

    private static function text(string $value): StringCell
    {
        return new StringCell($value, null);
    }

    private static function rubles(?int $minor): Cell
    {
        return null === $minor ? new EmptyCell(null, null) : new NumericCell($minor / 100, null);
    }
}
