<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceOrders;

use App\MarketplaceOrders\Domain\OrderStatus;
use App\MarketplaceOrders\Domain\WbSaleTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class WbSaleTranslatorTest extends TestCase
{
    private const KEY = 'wb:sales-report.daily:101';

    public function testSaleWithOrderDayInMoscow(): void
    {
        $sale = WbSaleTranslator::translate(self::KEY, self::row());

        self::assertNotNull($sale);
        self::assertSame(['srid-1', self::KEY, '2026-11-11', '245560011', 'M', 2, 238_000, OrderStatus::DELIVERED, 'Продажа'], [
            $sale->orderRef, $sale->lineKey, $sale->orderDate, $sale->marketplaceSku, $sale->size, $sale->quantity, $sale->amountMinor, $sale->status, $sale->rawStatus,
        ], 'orderDt 22:30 UTC — 11.11 по МСК; сумма = цена до СПП × количество');
    }

    public function testEmptySizeIsUnknown(): void
    {
        self::assertSame('UNKNOWN', WbSaleTranslator::translate(self::KEY, self::row(['techSize' => ' ']))?->size);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function notSales(): iterable
    {
        yield 'возврат' => [['docTypeName' => 'Возврат']];
        yield 'доставка' => [['docTypeName' => '', 'supplier_oper_name' => 'Логистика']];
        yield 'продажа без выручки (возмещение ПВЗ)' => [['retailPriceWithDisc' => 0]];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('notSales')]
    public function testNotASaleGivesNothing(array $override): void
    {
        self::assertNull(WbSaleTranslator::translate(self::KEY, self::row($override)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function brokenSales(): iterable
    {
        yield 'нет srid' => [['srid' => '']];
        yield 'нет nmId' => [['nmId' => null]];
        yield 'orderDt не разбирается' => [['orderDt' => 'потом']];
        yield 'не рубли' => [['currency' => 'KZT']];
    }

    /**
     * @param array<string, mixed> $override
     */
    #[DataProvider('brokenSales')]
    public function testBrokenSaleFailsTheDay(array $override): void
    {
        $this->expectException(\UnexpectedValueException::class);

        WbSaleTranslator::translate(self::KEY, self::row($override));
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return array<string, mixed>
     */
    private static function row(array $override = []): array
    {
        return $override + [
            'docTypeName' => ' Продажа', 'quantity' => 2, 'retailPriceWithDisc' => 1190, 'nmId' => 245560011, 'techSize' => 'M',
            'srid' => 'srid-1', 'orderDt' => '2026-11-10T22:30:00Z',
        ];
    }
}
