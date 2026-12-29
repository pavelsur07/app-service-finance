<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Xlsx;

use App\MarketplaceEconomics\Application\Action\SaveSelfBuyoutsAction;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutFileRow;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Первый лист файла отметок самовыкупа. Колонки ищутся по заголовку первой строки (порядок любой, свои колонки
 * не мешают): обязательные «Дата», «Артикул», «Штук»; необязательные «Цена продажи, ₽», «Маркетплейс», «Вознаграждение, ₽», «Цель».
 * Прежняя «Товар вернулся» не читается: возврат подразумевается. Значения — текстом, ячейка-дата — `Y-m-d`; пустые строки пропускаются.
 */
final readonly class SelfBuyoutXlsxReader
{
    /** Заголовок колонки (без регистра) → поле строки. */
    private const HEADERS = [
        'date' => ['дата', 'дата выкупа', 'дата самовыкупа'],
        'article' => ['артикул', 'sku', 'артикул или sku'],
        'quantity' => ['штук', 'шт', 'шт.', 'количество'],
        'salePrice' => ['цена продажи, ₽', 'цена продажи', 'цена продавца, ₽', 'цена продавца'],
        'channel' => ['маркетплейс', 'канал'],
        'agentFee' => ['вознаграждение, ₽', 'вознаграждение агента, ₽', 'вознаграждение'],
        'purpose' => ['цель', 'цель выкупа', 'цель самовыкупа'],
    ];
    private const REQUIRED = ['date' => 'Дата', 'article' => 'Артикул', 'quantity' => 'Штук'];

    /**
     * @return list<SelfBuyoutFileRow>
     */
    public function read(string $path): array
    {
        $options = new Options();
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new Reader($options);
        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                return $this->readSheet($sheet->getRowIterator());
            }
        } catch (OpenSpoutException) {
            throw new InvalidSelfBuyoutException('Файл не читается как xlsx.');
        } finally {
            $reader->close();
        }

        throw new InvalidSelfBuyoutException('Файл не читается как xlsx.');
    }

    /**
     * @param iterable<int, \OpenSpout\Common\Entity\Row> $rows
     *
     * @return list<SelfBuyoutFileRow>
     */
    private function readSheet(iterable $rows): array
    {
        $columns = null;
        $result = [];
        foreach ($rows as $number => $row) {
            $values = array_map(static fn (Cell $cell): string => self::text($cell instanceof Cell\FormulaCell ? $cell->getComputedValue() : $cell->getValue()), $row->getCells());
            if (null === $columns) {
                $columns = self::columns($values);
                continue;
            }
            $cells = array_map(static fn (?int $column): string => null === $column ? '' : ($values[$column] ?? ''), $columns);
            if ('' === implode('', $cells)) {
                continue;
            }
            if (\count($result) >= SaveSelfBuyoutsAction::MAX_BATCH) {
                throw new InvalidSelfBuyoutException(sprintf('В файле больше %d строк. Разбейте его на части.', SaveSelfBuyoutsAction::MAX_BATCH));
            }
            $result[] = new SelfBuyoutFileRow($number, $cells['date'], $cells['article'], $cells['quantity'], $cells['channel'], $cells['agentFee'], $cells['salePrice'], $cells['purpose']);
        }
        if (null === $columns) {
            throw new InvalidSelfBuyoutException('Файл пустой.');
        }

        return $result;
    }

    /**
     * @param array<int, string> $headers
     *
     * @return array{date: ?int, article: ?int, quantity: ?int, salePrice: ?int, channel: ?int, agentFee: ?int, purpose: ?int}
     */
    private static function columns(array $headers): array
    {
        $normalized = array_map(static fn (string $value): string => mb_strtolower(trim($value)), $headers);
        $columns = [];
        foreach (self::HEADERS as $field => $names) {
            $columns[$field] = null;
            foreach ($names as $name) {
                $index = array_search($name, $normalized, true);
                if (false !== $index) {
                    $columns[$field] = (int) $index;
                    break;
                }
            }
        }
        $missing = array_filter(self::REQUIRED, static fn (string $field): bool => null === $columns[$field], \ARRAY_FILTER_USE_KEY);
        if ([] !== $missing) {
            throw new InvalidSelfBuyoutException(sprintf('В первой строке нет колонок %s.', implode(', ', array_map(static fn (string $h): string => '«'.$h.'»', $missing))));
        }

        /* @var array{date: ?int, article: ?int, quantity: ?int, salePrice: ?int, channel: ?int, agentFee: ?int, purpose: ?int} $columns */
        return $columns;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            \is_string($value) => trim($value),
            \is_int($value) => (string) $value,
            // целое число из ячейки (длинный артикул) — без экспоненты
            \is_float($value) && floor($value) === $value && abs($value) < 1e15 => sprintf('%.0f', $value),
            \is_float($value) => sprintf('%.14G', $value),
            \is_bool($value) => $value ? 'да' : 'нет',
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            default => '',
        };
    }
}
