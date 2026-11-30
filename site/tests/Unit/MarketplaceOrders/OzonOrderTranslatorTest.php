<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceOrders;

use App\MarketplaceOrders\Domain\OrderStatus;
use App\MarketplaceOrders\Domain\OzonOrderTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OzonOrderTranslatorTest extends TestCase
{
    /**
     * @return iterable<string, array{string, OrderStatus, bool}>
     */
    public static function statuses(): iterable
    {
        foreach (['acceptance_in_progress', 'awaiting_registration', 'awaiting_approve', 'awaiting_packaging', 'awaiting_deliver', 'not_accepted', 'delivering', 'driver_pickup', 'arbitration', 'client_arbitration'] as $status) {
            yield $status => [$status, OrderStatus::ORDERED, true];
        }
        yield 'delivered' => ['delivered', OrderStatus::DELIVERED, true];
        foreach (['cancelled', 'cancelled_from_split_pending', 'returning', 'returned'] as $status) {
            yield $status => [$status, OrderStatus::CANCELLED, true];
        }
        yield 'неизвестный' => ['awaiting_teleport', OrderStatus::ORDERED, false];
        yield 'пустой' => ['', OrderStatus::ORDERED, false];
    }

    #[DataProvider('statuses')]
    public function testStatusDictionary(string $raw, OrderStatus $expected, bool $known): void
    {
        self::assertSame($expected, OzonOrderTranslator::status($raw));
        self::assertSame($known, OzonOrderTranslator::isKnown($raw));
    }

    public function testLinePerSkuWithAmountAndMoscowOrderDay(): void
    {
        $lines = OzonOrderTranslator::translate(self::posting([
            ['sku' => 11, 'offer_id' => 'A', 'quantity' => 3, 'price' => '1500.0000', 'currency_code' => 'RUB'],
            ['sku' => 12, 'offer_id' => 'B', 'quantity' => 1, 'price' => '99.9900'],
            ['sku' => 11, 'offer_id' => 'A', 'quantity' => 1, 'price' => '1400.0000'],
        ], '2026-11-10T21:30:00Z'), '2026-11-11');

        self::assertCount(2, $lines);
        [$first, $second] = $lines;
        self::assertSame(['0110-1', '11', '2026-11-11', '11', '', 4, 590_000, OrderStatus::DELIVERED, 'delivered'], [
            $first->orderRef, $first->lineKey, $first->orderDate, $first->marketplaceSku, $first->size, $first->quantity, $first->amountMinor, $first->status, $first->rawStatus,
        ], '21:30 UTC — следующий день по МСК; повтор SKU складывается');
        self::assertSame([1, 9_999], [$second->quantity, $second->amountMinor]);
    }

    public function testPriceObjectOfLiveApi(): void
    {
        // Живой ответ /v3/posting/fbo/list и /v4/posting/fbs/list: цена — {amount, currency}, currency_code — null.
        $lines = OzonOrderTranslator::translate(self::posting([
            ['sku' => 11, 'offer_id' => 'A', 'quantity' => 2, 'price' => ['amount' => '1500.5000', 'currency' => 'RUB'], 'currency_code' => null],
        ]), '2026-11-11');

        self::assertSame([2, 300_100], [$lines[0]->quantity, $lines[0]->amountMinor]);
    }

    public function testFbsPostingWithoutCreatedAtTakesWindowDay(): void
    {
        $payload = self::posting([['sku' => 11, 'quantity' => 1, 'price' => ['amount' => '10', 'currency' => 'RUB']]]);
        $payload['created_at'] = null;

        $lines = OzonOrderTranslator::translate($payload, '2026-11-11');

        self::assertSame(['2026-11-11', 1_000], [$lines[0]->orderDate, $lines[0]->amountMinor], 'FBS v4 не отдаёт created_at — день окна выгрузки');
    }

    public function testPostingOfAnotherDayIsSkipped(): void
    {
        self::assertSame([], OzonOrderTranslator::translate(self::posting([['sku' => 11, 'quantity' => 1, 'price' => '1']], '2026-11-10T20:59:59Z'), '2026-11-11'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function brokenPostings(): iterable
    {
        yield 'цена null' => [self::posting([['sku' => 11, 'quantity' => 1, 'price' => null]])];
        yield 'нет sku' => [self::posting([['quantity' => 1, 'price' => '1']])];
        yield 'количество 0' => [self::posting([['sku' => 11, 'quantity' => 0, 'price' => '1']])];
        yield 'валюта не рубль' => [self::posting([['sku' => 11, 'quantity' => 1, 'price' => '1', 'currency_code' => 'CNY']])];
        yield 'цена-объект не в рублях' => [self::posting([['sku' => 11, 'quantity' => 1, 'price' => ['amount' => '1', 'currency' => 'CNY']]])];
        yield 'цена-объект без суммы' => [self::posting([['sku' => 11, 'quantity' => 1, 'price' => ['currency' => 'RUB']]])];
        yield 'дата заказа не ISO' => [self::posting([['sku' => 11, 'quantity' => 1, 'price' => '1']], 'вчера')];
        yield 'нет номера' => [['status' => 'delivered', 'created_at' => '2026-11-11T09:00:00Z', 'products' => []]];
        yield 'дата не разбирается' => [self::posting([], 'вчера')];
        yield 'товары не список' => [['posting_number' => 'P', 'status' => 'delivered', 'created_at' => '2026-11-11T09:00:00Z', 'products' => null]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('brokenPostings')]
    public function testBrokenPostingFailsTheDay(array $payload): void
    {
        $this->expectException(\UnexpectedValueException::class);

        OzonOrderTranslator::translate($payload, '2026-11-11');
    }

    /**
     * @param list<array<string, mixed>> $products
     *
     * @return array<string, mixed>
     */
    private static function posting(array $products, string $createdAt = '2026-11-11T09:00:00Z'): array
    {
        return ['posting_number' => '0110-1', 'status' => 'delivered', 'created_at' => $createdAt, 'products' => $products];
    }
}
