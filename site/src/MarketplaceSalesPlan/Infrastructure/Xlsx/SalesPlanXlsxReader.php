<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Infrastructure\Xlsx;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Читает первый лист файла плана. Колонки ищутся по заголовку первой строки, поэтому пользователь может
 * переставлять колонки и добавлять свои. Значения отдаются текстом: число — 14 значащими цифрами (дробь
 * вида 0,0000004 остаётся дробью и не проходит проверку, а не округляется до 0), ячейка-дата — `Y-m-d`.
 * Полностью пустые строки пропускаются, номер строки — как в Excel.
 */
final readonly class SalesPlanXlsxReader
{
    public const int MAX_ROWS = 60_000;

    public function __construct(
        private int $maxRows = self::MAX_ROWS,
    ) {
    }

    /**
     * @return list<SalesPlanFileRow>
     */
    public function read(string $path): array
    {
        // Пустые строки сохраняются, чтобы номер строки в ошибках совпадал с номером в Excel.
        $options = new Options();
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                return $this->readSheet($sheet->getRowIterator());
            }
        } catch (OpenSpoutException) {
            throw new InvalidSalesPlanException('Файл не читается как xlsx.');
        } finally {
            $reader->close();
        }

        throw new InvalidSalesPlanException('Файл не читается как xlsx.');
    }

    /**
     * @param iterable<int, \OpenSpout\Common\Entity\Row> $rows
     *
     * @return list<SalesPlanFileRow>
     */
    private function readSheet(iterable $rows): array
    {
        $columns = null;
        $result = [];

        foreach ($rows as $number => $row) {
            // У формулы берём вычисленное Excel значение: getValue() отдал бы её текст «=…».
            $values = array_map(static fn (Cell $cell): string => self::text($cell instanceof Cell\FormulaCell ? $cell->getComputedValue() : $cell->getValue()), $row->getCells());

            if (null === $columns) {
                $columns = self::columns($values);
                continue;
            }

            $cells = array_map(static fn (int $column): string => $values[$column] ?? '', $columns);
            if ('' === implode('', $cells)) {
                continue;
            }
            if (\count($result) >= $this->maxRows) {
                throw new InvalidSalesPlanException(sprintf('В файле больше %d строк. Разбейте его на части.', $this->maxRows));
            }

            $result[] = new SalesPlanFileRow($number, $cells['listingId'], $cells['date'], $cells['qty'], $cells['check'], $cells['unitCost']);
        }

        if (null === $columns) {
            throw new InvalidSalesPlanException('Файл пустой.');
        }

        return $result;
    }

    /**
     * @param array<int, string> $headers
     *
     * @return array{listingId: int, date: int, qty: int, check: int, unitCost: int}
     */
    private static function columns(array $headers): array
    {
        $normalized = array_map(static fn (string $value): string => mb_strtolower($value), $headers);
        $columns = array_map(
            static fn (string $header): int|false => array_search(mb_strtolower($header), $normalized, true),
            SalesPlanXlsxWriter::KEY_HEADERS,
        );
        $missing = array_keys(array_filter($columns, static fn (int|false $column): bool => false === $column));
        if ([] !== $missing) {
            throw new InvalidSalesPlanException(sprintf('В первой строке нет колонок %s. Скачайте файл кнопкой «Скачать план».', implode(', ', array_map(static fn (string $key): string => '«'.SalesPlanXlsxWriter::KEY_HEADERS[$key].'»', $missing))));
        }

        return [
            'listingId' => (int) $columns['listingId'],
            'date' => (int) $columns['date'],
            'qty' => (int) $columns['qty'],
            'check' => (int) $columns['check'],
            'unitCost' => (int) $columns['unitCost'],
        ];
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            \is_string($value) => trim($value),
            \is_int($value) => (string) $value,
            \is_float($value) => sprintf('%.14G', $value),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            default => '',
        };
    }
}
