<?php

declare(strict_types=1);

namespace App\Marketplace\Ozon\Infrastructure\Api;

use App\Marketplace\Exception\MarketplaceInvalidApiResponseException;

/**
 * CSV отчёта о реализации → строки в форме снятого `/v2/finance/realization`, чтобы обработка и сверка читали один формат.
 * Сверено на проде 08.12.2026: октябрь из CSV и из JSON совпал по строкам, количеству и суммам.
 *
 * @phpstan-type Commission array<string, float|int>
 * @phpstan-type RealizationRow array{rowNumber: int, commission_ratio: float, seller_price_per_instance: float, item: array{sku: int, name: string, barcode: string, offer_id: string}, delivery_commission: Commission|null, return_commission: Commission|null}
 */
final class OzonRealizationCsvParser
{
    private const COMMISSION_AMOUNTS = ['amount', 'bank_coinvestment', 'bonus', 'commission', 'compensation', 'pick_up_point_coinvestment', 'price_per_instance', 'standard_fee', 'stars', 'total'];

    /**
     * @return list<RealizationRow>
     *
     * @throws MarketplaceInvalidApiResponseException файл не похож на отчёт: нет колонки, оборвана строка, не число
     */
    public static function parse(string $csv): array
    {
        $stream = fopen('php://temp', 'w+');
        if (false === $stream) {
            throw new \RuntimeException('Cannot open a temporary stream.');
        }

        try {
            fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
            rewind($stream);

            $columns = fgetcsv($stream, null, ',', '"', '');
            if (false === $columns || [null] === $columns) {
                throw self::invalid('file is empty');
            }
            $columns = array_map(strval(...), $columns);
            if (\count(array_unique($columns)) !== \count($columns)) {
                throw self::invalid('duplicate columns');
            }

            $rows = [];
            while (false !== ($cells = fgetcsv($stream, null, ',', '"', ''))) {
                if ([null] === $cells) {
                    continue;
                }
                $line = \count($rows) + 1;
                if (\count($cells) !== \count($columns)) {
                    throw self::invalid(sprintf('row %d has %d cells instead of %d', $line, \count($cells), \count($columns)));
                }
                $rows[] = self::row(array_combine($columns, array_map(strval(...), $cells)), $line);
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, string> $cells
     *
     * @return RealizationRow
     */
    private static function row(array $cells, int $line): array
    {
        return [
            'rowNumber' => self::integer($cells, 'row_number', $line),
            'commission_ratio' => self::number($cells, 'commission_ratio', $line),
            'seller_price_per_instance' => self::number($cells, 'seller_price_per_instance', $line),
            'item' => [
                'sku' => self::integer($cells, 'item_sku', $line),
                'name' => self::cell($cells, 'item_name', $line),
                'barcode' => self::cell($cells, 'item_barcode', $line),
                'offer_id' => self::cell($cells, 'item_offer_id', $line),
            ],
            'delivery_commission' => self::commission($cells, 'delivery_commission_', $line),
            'return_commission' => self::commission($cells, 'return_commission_', $line),
        ];
    }

    /**
     * @param array<string, string> $cells
     *
     * @return Commission|null
     */
    private static function commission(array $cells, string $prefix, int $line): ?array
    {
        $commission = ['quantity' => self::integer($cells, $prefix.'quantity', $line)];
        foreach (self::COMMISSION_AMOUNTS as $field) {
            $commission[$field] = self::number($cells, $prefix.$field, $line);
        }

        // Нет продажи (возврата) в строке — CSV отдаёт нули, прежний JSON отдавал null.
        return [] === array_filter($commission, static fn (float|int $value): bool => 0.0 !== (float) $value) ? null : $commission;
    }

    /** @param array<string, string> $cells */
    private static function integer(array $cells, string $column, int $line): int
    {
        $value = self::cell($cells, $column, $line);

        return ctype_digit($value) ? (int) $value : throw self::invalid(sprintf('row %d: "%s" is not an integer', $line, $column));
    }

    /** @param array<string, string> $cells */
    private static function number(array $cells, string $column, int $line): float
    {
        $value = self::cell($cells, $column, $line);

        return 1 === preg_match('~^-?\d+(\.\d+)?$~D', $value) ? (float) $value : throw self::invalid(sprintf('row %d: "%s" is not a number', $line, $column));
    }

    /** @param array<string, string> $cells */
    private static function cell(array $cells, string $column, int $line): string
    {
        return $cells[$column] ?? throw self::invalid(sprintf('row %d: no column "%s"', $line, $column));
    }

    private static function invalid(string $reason): MarketplaceInvalidApiResponseException
    {
        return new MarketplaceInvalidApiResponseException('Ozon realization CSV: '.$reason.'.', 200, '', '', '');
    }
}
