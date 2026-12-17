<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Export;

use App\Finance\Enum\PLValueFormat;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

final readonly class PlReportXlsxExporter
{
    private const HEADER_BG_COLOR = '2563EB';

    /**
     * @param list<array{id: string, label: string}> $columns
     * @param list<array{id: string, code: ?string, name: string, level: int, type: string}> $rows
     * @param array<string, array<string, float>> $rawValues
     * @param array<string, PLValueFormat> $formats
     * @param list<string> $warnings предупреждения расчёта — под таблицей, как на странице отчёта
     */
    public function export(
        string $sheetName,
        array $columns,
        array $rows,
        array $rawValues,
        array $formats,
        bool $showMetaColumns,
        string $outputPath,
        array $warnings = [],
    ): void {
        $writer = new Writer();
        $writer->openToFile($outputPath);

        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName($sheetName);
            $sheet->setColumnWidth(40, 1);
            if ($showMetaColumns) {
                $sheet->setColumnWidth(18, 2, 3);
            }
            if ([] !== $columns) {
                $firstValueColumn = $showMetaColumns ? 4 : 2;
                $sheet->setColumnWidthForRange(18, $firstValueColumn, $firstValueColumn + \count($columns) - 1);
            }

            $writer->addRow($this->buildHeaderRow($columns, $showMetaColumns));

            foreach ($rows as $index => $row) {
                $hasChildren = isset($rows[$index + 1]) && $rows[$index + 1]['level'] > $row['level'];
                $writer->addRow($this->buildDataRow(
                    $row,
                    $columns,
                    $rawValues[$row['id']] ?? [],
                    $formats[$row['id']] ?? PLValueFormat::MONEY,
                    $showMetaColumns,
                    $hasChildren,
                ));
            }

            foreach ([] === $warnings ? [] : ['', 'Предупреждения:', ...$warnings] as $line) {
                $writer->addRow(new Row([new StringCell($line, null)]));
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * @param list<array{id: string, label: string}> $columns
     */
    private function buildHeaderRow(array $columns, bool $showMetaColumns): Row
    {
        $headers = ['Строка'];
        if ($showMetaColumns) {
            $headers[] = 'Код';
            $headers[] = 'Тип';
        }
        foreach ($columns as $column) {
            $headers[] = $column['label'];
        }

        $style = (new Style())
            ->setFontBold()
            ->setFontColor(Color::WHITE)
            ->setBackgroundColor(self::HEADER_BG_COLOR)
            ->setCellAlignment(CellAlignment::CENTER)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER);

        // Метки колонок в разрезе по проектам — названия проектов пользователя: только текст.
        return new Row(array_map(static fn (string $label): StringCell => new StringCell($label, $style), $headers));
    }

    /**
     * @param array{id: string, code: ?string, name: string, level: int, type: string} $row
     * @param list<array{id: string, label: string}> $columns
     * @param array<string, float> $rawValues
     */
    private function buildDataRow(
        array $row,
        array $columns,
        array $rawValues,
        PLValueFormat $format,
        bool $showMetaColumns,
        bool $hasChildren,
    ): Row {
        $cells = [new StringCell(str_repeat("\u{00A0}\u{00A0}", max(0, $row['level'] - 1)).$row['name'], null)];
        if ($showMetaColumns) {
            $cells[] = new StringCell((string) ($row['code'] ?? '—'), null);
            $cells[] = new StringCell((string) $row['type'], null);
        }

        $valueStyle = (new Style())
            ->setFormat($this->numberFormat($format))
            ->setCellAlignment(CellAlignment::RIGHT);
        $totalValueStyle = (clone $valueStyle)->setFontBold();
        foreach ($columns as $column) {
            $value = $rawValues[$column['id']] ?? null;
            $style = '_total' === $column['id'] ? $totalValueStyle : $valueStyle;
            $cells[] = Cell::fromValue($value, $style);
        }

        return new Row($cells, $hasChildren ? (new Style())->setFontBold() : null);
    }

    private function numberFormat(PLValueFormat $format): string
    {
        return match ($format) {
            PLValueFormat::PERCENT => '0.0%;(0.0%);0.0%',
            PLValueFormat::RATIO => '0.0000;(0.0000);0.0000',
            PLValueFormat::MONEY, PLValueFormat::QTY => '#,##0.00;(#,##0.00);0.00',
        };
    }
}
