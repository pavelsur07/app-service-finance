<?php

declare(strict_types=1);

namespace App\Tests\Support\Marketplace;

use Symfony\Component\HttpClient\Response\MockResponse;

/** Ответы Ozon на цепочку «номер отчёта → заказ → статус → CSV»; форма снята с прода 08.12.2026. */
final class OzonRealizationApiFixture
{
    private const COMMISSION = ['amount', 'bank_coinvestment', 'bonus', 'commission', 'compensation', 'pick_up_point_coinvestment', 'price_per_instance', 'quantity', 'standard_fee', 'stars', 'total'];

    /**
     * @param list<array<string, string>> $rows колонки CSV, отличные от значений по умолчанию
     *
     * @return list<MockResponse>
     */
    public static function chain(array $rows, string $from = '2026-9-1', string $to = '2026-09-30'): array
    {
        return [
            new MockResponse(json_encode(['reports' => [['number' => '21213023', 'from' => $from, 'to' => $to]]], \JSON_THROW_ON_ERROR)),
            new MockResponse('{"code":"REPORT_1"}'),
            new MockResponse('{"result":{"status":"success","error":"","file":"https://files.example/report.csv?signature=secret"}}'),
            new MockResponse(self::csv($rows)),
        ];
    }

    /** @param list<array<string, string>> $rows */
    public static function csv(array $rows): string
    {
        $columns = ['row_number', 'commission_ratio', 'seller_price_per_instance', 'item_sku', 'item_barcode', 'item_name', 'item_offer_id', 'item_article'];
        foreach (['delivery', 'return'] as $side) {
            foreach (self::COMMISSION as $field) {
                $columns[] = $side.'_commission_'.$field;
            }
        }
        $lines = [implode(',', $columns)];
        foreach ($rows as $i => $row) {
            $row += ['row_number' => (string) ($i + 1), 'item_barcode' => '4620324480126', 'item_name' => 'Товар', 'item_offer_id' => 'A-1', 'item_article' => 'A-1'];
            $lines[] = implode(',', array_map(
                static fn (string $column): string => '"'.str_replace('"', '""', $row[$column] ?? (str_ends_with($column, '_quantity') ? '0' : '0.000000')).'"',
                $columns,
            ));
        }

        return implode("\n", $lines)."\n";
    }
}
