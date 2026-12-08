<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\Ozon\Infrastructure\Api;

use App\Marketplace\Exception\MarketplaceInvalidApiResponseException;
use App\Marketplace\Ozon\Infrastructure\Api\OzonRealizationCsvParser;
use App\Tests\Support\Marketplace\OzonRealizationApiFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OzonRealizationCsvParserTest extends TestCase
{
    public function testRowsKeepTheShapeOfTheRetiredJsonMethod(): void
    {
        $rows = OzonRealizationCsvParser::parse(OzonRealizationApiFixture::csv([
            [
                'commission_ratio' => '0.500000', 'seller_price_per_instance' => '2500.000000', 'item_sku' => '1780885235',
                'item_name' => 'Свеча "Спа", 220 мл'."\n".'ручная работа', 'item_offer_id' => 'РТ-00000355',
                'delivery_commission_amount' => '2743.840000', 'delivery_commission_price_per_instance' => '1371.920000', 'delivery_commission_quantity' => '2',
            ],
            ['item_sku' => '2', 'return_commission_price_per_instance' => '2274.090000', 'return_commission_quantity' => '1'],
        ]));

        self::assertCount(2, $rows);
        self::assertSame(1, $rows[0]['rowNumber']);
        self::assertSame(0.5, $rows[0]['commission_ratio']);
        self::assertSame(2500.0, $rows[0]['seller_price_per_instance']);
        self::assertSame(
            ['sku' => 1780885235, 'name' => 'Свеча "Спа", 220 мл'."\n".'ручная работа', 'barcode' => '4620324480126', 'offer_id' => 'РТ-00000355'],
            $rows[0]['item'],
        );
        self::assertSame(1371.92, $rows[0]['delivery_commission']['price_per_instance'] ?? null);
        self::assertSame(2743.84, $rows[0]['delivery_commission']['amount'] ?? null);
        self::assertSame(2, $rows[0]['delivery_commission']['quantity'] ?? null);
        // Прежний метод отдавал null, а не нули, когда продажи или возврата в строке нет.
        self::assertNull($rows[0]['return_commission']);
        self::assertNull($rows[1]['delivery_commission']);
        self::assertSame(2274.09, $rows[1]['return_commission']['price_per_instance'] ?? null);
    }

    public function testHeaderOnlyFileHasNoRows(): void
    {
        self::assertSame([], OzonRealizationCsvParser::parse("\xEF\xBB\xBF".OzonRealizationApiFixture::csv([])));
    }

    #[DataProvider('brokenFiles')]
    public function testBrokenFileIsRejectedInsteadOfLoadingZeros(string $csv): void
    {
        $this->expectException(MarketplaceInvalidApiResponseException::class);

        OzonRealizationCsvParser::parse($csv);
    }

    /** @return iterable<string, array{string}> */
    public static function brokenFiles(): iterable
    {
        $csv = OzonRealizationApiFixture::csv([['item_sku' => '1']]);

        yield 'пустой файл' => [''];
        yield 'колонка переименована' => [str_replace('delivery_commission_price_per_instance', 'delivery_price', $csv)];
        yield 'колонка повторяется' => [str_replace('delivery_commission_total', 'delivery_commission_amount', $csv)];
        yield 'строка оборвана' => [substr($csv, 0, -40)];
        yield 'сумма не число' => [OzonRealizationApiFixture::csv([['item_sku' => '1', 'delivery_commission_amount' => '1 371,92']])];
        yield 'дробное количество' => [OzonRealizationApiFixture::csv([['item_sku' => '1', 'delivery_commission_quantity' => '1.5']])];
        yield 'нет SKU' => [OzonRealizationApiFixture::csv([['item_sku' => '']])];
    }
}
