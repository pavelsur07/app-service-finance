<?php

declare(strict_types=1);

namespace App\Marketplace\Inventory\Infrastructure\Export;

use App\Marketplace\Enum\MarketplaceType;
use PhpOffice\PhpSpreadsheet\Cell\AddressRange;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

final readonly class InventoryCostXlsExporter
{
    /** @param iterable<array<string, mixed>> $rows */
    public function write(iterable $rows, string $path): void
    {
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $this->prepareSheet($sheet, 1);
        $line = 1;

        foreach ($rows as $row) {
            if (AddressRange::MAX_ROW_XLS === $line) {
                $sheet = $book->createSheet();
                $this->prepareSheet($sheet, $book->getSheetCount());
                $line = 1;
            }

            ++$line;
            $sheet->setCellValue('B'.$line, (float) ($row['cost_price'] ?? 0));
            if (null !== $row['cost_from']) {
                $sheet->setCellValue('I'.$line, Date::dateTimeToExcel(new \DateTimeImmutable($row['cost_from'])));
            }

            $text = [
                'A' => $row['barcode'],
                'C' => MarketplaceType::from($row['marketplace'])->getDisplayName(),
                'D' => $row['marketplace_sku'],
                'E' => $row['supplier_sku'],
                'F' => $row['product_name'] ?? $row['listing_name'] ?? $row['marketplace_sku'],
                'G' => $row['internal_article'],
                'H' => $row['cost_currency'],
                'J' => null === $row['cost_price'] ? 'Не установлена' : 'Установлена',
            ];
            foreach ($text as $column => $value) {
                if (null !== $value) {
                    $sheet->setCellValueExplicit($column.$line, $value, DataType::TYPE_STRING);
                }
            }
        }

        $book->setActiveSheetIndex(0);
        (new Xls($book))->save($path);
    }

    private function prepareSheet(Worksheet $sheet, int $number): void
    {
        $sheet->setTitle('Себестоимость '.$number);
        $sheet->fromArray([
            'Баркод', 'Себестоимость', 'Маркетплейс', 'SKU маркетплейса', 'Артикул продавца',
            'Наименование товара', 'Внутренний артикул товара', 'Валюта', 'Себестоимость действует с', 'Статус себестоимости',
        ]);
        $sheet->getStyle('A1:J1')->getFont()->setBold(true);
        $sheet->getStyle('B:B')->getNumberFormat()->setFormatCode('0.00');
        $sheet->getStyle('I:I')->getNumberFormat()->setFormatCode('dd.mm.yyyy');
        $sheet->freezePane('A2');
        $sheet->setSelectedCell('A2');
        foreach (['A' => 22, 'B' => 18, 'C' => 20, 'D' => 23, 'E' => 24, 'F' => 50, 'G' => 30, 'H' => 12, 'I' => 30, 'J' => 26] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }
}
