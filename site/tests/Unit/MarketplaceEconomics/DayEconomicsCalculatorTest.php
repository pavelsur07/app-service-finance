<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceEconomics;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Domain\DayEconomics;
use App\MarketplaceEconomics\Domain\DayEconomicsCalculator as Calc;
use App\MarketplaceEconomics\Domain\EconomicsLevel;
use App\MarketplaceEconomics\Domain\SalePrices;
use App\MarketplaceEconomics\Domain\SelfBuyoutMark;
use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use App\MarketplaceOperations\Application\DTO\OperationRecord;
use App\MarketplaceOperations\Enum\OperationKind as K;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DayEconomicsCalculatorTest extends TestCase
{
    private const A = '0192f0a0-0000-7000-8000-00000000000a';
    private const B = '0192f0a0-0000-7000-8000-00000000000b';

    public function testLevelsCostPriceAndInvariant(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 300000, 3),
            $this->op(self::A, K::RETURN, -100000, 1),
            $this->op(self::A, K::SPP, 20000),
            $this->op(self::A, K::COMMISSION, -30000),
            $this->op(self::A, K::PROMO_STARS, -5000),
            $this->op(self::B, K::SALE, 100000, 1),
            $this->op(null, K::SUBSCRIPTION, -9000),
        ], [self::A => '400.50']);

        // канон без справочного СПП
        self::assertSame(300000 - 100000 - 30000 - 5000 + 100000 - 9000, $day->canonMinor);
        // A: продано 3 − 1 = 2 шт. × 400,50; у B цены нет
        self::assertSame([-80100, 1], [$day->costPriceMinor, $day->withoutCostPrice]);
        self::assertSame(['revenue' => 200000, 'cost_price' => -80100, 'md1' => -30000, 'md2' => -5000 - 6000, 'overhead' => 0, 'info' => 20000, 'external' => 0], $this->byLevel($day, self::A));
        // подписка — продвижение (СМ2) по выручке 200 000 : 100 000, в своей статье
        self::assertSame(-3000, $this->sum($day, self::B, EconomicsLevel::MD2));
        self::assertSame([-3000, Calc::KEY_REVENUE], [$this->line($day, self::B, K::SUBSCRIPTION->value)?->amountMinor, $this->line($day, self::B, K::SUBSCRIPTION->value)?->allocationKey]);
        self::assertSame(0, $day->unallocatedMinor);
        $this->assertBalanced($day);
    }

    public function testCostPriceOfSalesAndReturnsIsWrittenAsSeparateLines(): void
    {
        $c = '0192f0a0-0000-7000-8000-00000000000c';
        $day = $this->calc([
            $this->op(self::A, K::SALE, 300000, 3),
            $this->op(self::A, K::RETURN, -100000, 1),
            $this->op(self::B, K::RETURN, -50000, -1),
            $this->op($c, K::SALE, 10000, 1),
            $this->op($c, K::RETURN, -10000, 1),
        ], [self::A => '400.50', self::B => '100.00']);

        // A: продано 3 × 400,50 и возвращено 1 × 400,50 — две строки, нетто как раньше; B: только возврат (WB — штуки со знаком)
        self::assertSame([-120150, 3], [$this->line($day, self::A, Calc::COST_PRICE)?->amountMinor, $this->line($day, self::A, Calc::COST_PRICE)?->quantity]);
        self::assertSame([40050, 1], [$this->line($day, self::A, Calc::COST_PRICE_RETURN)?->amountMinor, $this->line($day, self::A, Calc::COST_PRICE_RETURN)?->quantity]);
        self::assertNull($this->line($day, self::B, Calc::COST_PRICE));
        self::assertSame([10000, 1], [$this->line($day, self::B, Calc::COST_PRICE_RETURN)?->amountMinor, $this->line($day, self::B, Calc::COST_PRICE_RETURN)?->quantity]);
        self::assertSame(EconomicsLevel::COST_PRICE, $this->line($day, self::B, Calc::COST_PRICE_RETURN)?->level);
        // C без цены: продажа и возврат в один день — строк нет, листинг без себестоимости
        self::assertSame([null, null], [$this->line($day, $c, Calc::COST_PRICE), $this->line($day, $c, Calc::COST_PRICE_RETURN)]);
        self::assertSame([-120150 + 40050 + 10000, 1], [$day->costPriceMinor, $day->withoutCostPrice]);
        $this->assertBalanced($day);
    }

    public function testAdsByLegacySharesOfOwnKindStorageByStockAndRounding(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 100000, 1),
            $this->op(null, K::ADS_CPC, -1000),
            $this->op(null, K::ADS_PAY_PER_ORDER, -500),
            $this->op(null, K::STORAGE, -100),
        ], [], ['ads_cpc' => [self::A => '1.00', self::B => '2.00', 'gone' => '0'], 'ads_pay_per_order' => [self::B => '5.00']], [self::A => 1.0, self::B => 2.0]);

        // клики 1000 по 1 : 2 → 333 / 667 (наибольший остаток); оплата за заказ 500 — только B;
        // хранение 100 по остатку 1 : 2 → 33 / 67 — в СМ3, как в итоге кабинета и в шаблоне ОПиУ
        self::assertSame([-333, -1167], [$this->sum($day, self::A, EconomicsLevel::MD2), $this->sum($day, self::B, EconomicsLevel::MD2)]);
        self::assertSame('legacy_order_share', $this->lineByKey($day, self::B, 'legacy_order_share')?->allocationKey);
        self::assertSame([-33, -67], [$this->sum($day, self::A, EconomicsLevel::OVERHEAD), $this->sum($day, self::B, EconomicsLevel::OVERHEAD)]);
        self::assertSame([0, 0], [$this->sum($day, self::A, EconomicsLevel::MD1), $this->sum($day, self::B, EconomicsLevel::MD1)]);
        self::assertSame(Calc::KEY_STOCK, $this->line($day, self::B, Calc::STORAGE_SHARE)?->allocationKey);
        self::assertSame(0, $day->unallocatedMinor);
        $this->assertBalanced($day);
    }

    public function testWithoutWeightsEverythingStaysUnallocated(): void
    {
        // нет выручки, нет остатков, нет статистики оплаты за заказ в легаси: хранение уходит к общим, а им некуда
        $day = $this->calc([
            $this->op(self::A, K::RETURN, -5000, 1),
            $this->op(null, K::STORAGE, -700),
            $this->op(null, K::ADS_PAY_PER_ORDER, -300),
            $this->op(null, K::SALE, 2000, 1),
        ], [], ['ads_cpc' => [self::A => '9.00']]);

        self::assertSame(-700 - 300 + 2000, $day->unallocatedMinor);
        self::assertNull($this->line($day, self::A, Calc::OVERHEAD_SHARE));
        $this->assertBalanced($day);
    }

    public function testDirectCostWithoutSkuIsAllocatedByRevenue(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 100000, 1),
            $this->op(self::B, K::SALE, 100000, 1),
            $this->op(null, K::LOGISTICS_TO, -1001),
        ]);

        // затрата СМ1 без SKU остаётся в СМ1 и в своей статье: у SKU — «Лог. туда», а не «Склад и пр. МП»;
        // логистика до покупателя — по проданным штукам (1 : 1)
        self::assertSame([-501, -500], [$this->sum($day, self::A, EconomicsLevel::MD1), $this->sum($day, self::B, EconomicsLevel::MD1)]);
        self::assertSame(Calc::KEY_SALES_QTY, $this->line($day, self::A, K::LOGISTICS_TO->value)?->allocationKey);
        self::assertSame(0, $this->sum($day, self::A, EconomicsLevel::OVERHEAD));
        $this->assertBalanced($day);
    }

    public function testFullyAllocatedDayLeavesNothingWithoutSkuOnAnyLevel(): void
    {
        // регрессия 21.11: drop-off и хранение без SKU давали «Нераспределено» −X в СМ1/СМ2 и +X в «Склад и пр. МП»
        $day = $this->calc([
            $this->op(self::A, K::SALE, 300000, 1),
            $this->op(self::B, K::SALE, 100000, 1),
            $this->op(null, K::LOGISTICS_TO_DROPOFF, -1001),
            $this->op(null, K::STORAGE, -100),
            $this->op(null, K::SUBSCRIPTION, -500),
            $this->op(null, K::COMPENSATION, 1200),
        ], [], [], [self::A => 3.0]);

        self::assertSame(array_fill_keys(array_map(static fn (EconomicsLevel $l): string => $l->value, EconomicsLevel::cases()), 0), $this->byLevel($day, null));
        // drop-off по проданным штукам 1 : 1 (не по выручке 3 : 1); подписка (СМ2) по выручке 3 : 1;
        // СМ3: хранение — только A (остаток есть только у него), компенсация по выручке 3 : 1
        self::assertSame([-501, -500], [$this->sum($day, self::A, EconomicsLevel::MD1), $this->sum($day, self::B, EconomicsLevel::MD1)]);
        self::assertSame([-375, -125], [$this->sum($day, self::A, EconomicsLevel::MD2), $this->sum($day, self::B, EconomicsLevel::MD2)]);
        self::assertSame([-100 + 900, 300], [$this->sum($day, self::A, EconomicsLevel::OVERHEAD), $this->sum($day, self::B, EconomicsLevel::OVERHEAD)]);
        self::assertSame(0, $day->unallocatedMinor);
        $this->assertBalanced($day);
    }

    public function testShipmentCostsBySoldQtyOtherDirectByRevenue(): void
    {
        // A дорогой (3 000 ₽ × 1 шт.), B дешёвый (1 000 ₽ × 3 шт., 1 возврат): плата за отправление идёт за штуки, эквайринг — за рубли
        $day = $this->calc([
            $this->op(self::A, K::SALE, 300000, 1),
            $this->op(self::B, K::SALE, 300000, 3),
            $this->op(self::B, K::RETURN, -100000, 1),
            $this->op(null, K::LOGISTICS_TO_DROPOFF, -400),
            $this->op(null, K::LOGISTICS_TO_LAST_MILE, -800),
            $this->op(null, K::ACQUIRING, -400),
        ]);

        // отгружено A 1 шт., B 3 шт. (возврат отгрузку не отменяет): drop-off 100 / 300, последняя миля 200 / 600
        self::assertSame([-100, -300], [$this->line($day, self::A, K::LOGISTICS_TO_DROPOFF->value)?->amountMinor, $this->line($day, self::B, K::LOGISTICS_TO_DROPOFF->value)?->amountMinor]);
        self::assertSame([-200, -600], [$this->line($day, self::A, K::LOGISTICS_TO_LAST_MILE->value)?->amountMinor, $this->line($day, self::B, K::LOGISTICS_TO_LAST_MILE->value)?->amountMinor]);
        // эквайринг — по выручке 3 000 : 2 000 (у B продажи минус возврат) → 3 : 2
        self::assertSame([-240, -160], [$this->line($day, self::A, K::ACQUIRING->value)?->amountMinor, $this->line($day, self::B, K::ACQUIRING->value)?->amountMinor]);
        self::assertSame(Calc::KEY_SALES_QTY, $this->line($day, self::A, K::LOGISTICS_TO_DROPOFF->value)?->allocationKey);
        self::assertSame(0, $day->unallocatedMinor);
        $this->assertBalanced($day);
    }

    public function testShipmentCostsFallBackToRevenueWithoutShippedQty(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 300000),
            $this->op(self::B, K::SALE, 100000),
            $this->op(null, K::LOGISTICS_TO_DROPOFF, -400),
        ]);

        self::assertSame([-300, -100], [$this->sum($day, self::A, EconomicsLevel::MD1), $this->sum($day, self::B, EconomicsLevel::MD1)]);
        self::assertSame(Calc::KEY_REVENUE, $this->line($day, self::A, K::LOGISTICS_TO_DROPOFF->value)?->allocationKey);
        $this->assertBalanced($day);
    }

    public function testStorageWithoutStockFallsBackToRevenueInOverhead(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 100000, 1),
            $this->op(self::B, K::SALE, 100000, 1),
            $this->op(null, K::STORAGE, -100),
        ]);

        self::assertSame([-50, -50], [$this->sum($day, self::A, EconomicsLevel::OVERHEAD), $this->sum($day, self::B, EconomicsLevel::OVERHEAD)]);
        self::assertSame(Calc::KEY_REVENUE, $this->line($day, self::A, Calc::STORAGE_SHARE)?->allocationKey);
        self::assertSame(0, $this->sum($day, self::A, EconomicsLevel::MD1));
        self::assertSame(0, $day->unallocatedMinor);
        $this->assertBalanced($day);
    }

    public function testForeignCurrencyFailsTheDay(): void
    {
        $this->expectException(\DomainException::class);
        (new Calc())->calculate([new OperationRecord(self::A, K::SALE, 'ozon:field:sale_amount', 100, 'KZT', 1)], [], [], []);
    }

    public function testSelfBuyoutMovesShareOfSkuDayToPromotionAndKeepsCanonIdentity(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 300000, 3),
            $this->op(self::A, K::RETURN, -100000, 1),
            $this->op(self::A, K::SPP, 30000),
            $this->op(self::A, K::COMMISSION, -60000),
            $this->op(self::A, K::LOGISTICS_TO, -15000),
            $this->op(self::A, K::ACQUIRING, -3000),
            $this->op(self::A, K::LOGISTICS_BACK, -7000),
            $this->op(self::B, K::SALE, 100000, 1),
        ], [self::A => '400.50'], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 20000, true)]]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        // доля 1 / 3: продажа, СПП, комиссия, логистика до покупателя, эквайринг; обратная логистика и возврат — нет
        self::assertSame([-100000, -1], [$sb['sale']->amountMinor, $sb['sale']->quantity]);
        self::assertSame([-10000, 20000, 5000, 1000], [$sb['spp']->amountMinor, $sb['commission']->amountMinor, $sb['logistics_to']->amountMinor, $sb['acquiring']->amountMinor]);
        self::assertArrayNotHasKey('logistics_back', $sb);
        self::assertArrayNotHasKey('return', $sb);
        // СМ2 «Самовыкупы» из канона: 100 000 − 20 000 − 5 000 − 1 000
        self::assertSame([74000, EconomicsLevel::MD2], [$sb['self_buyout|md2']->amountMinor, $sb['self_buyout|md2']->level]);
        // вне канона: оплата за товар = цена покупателя −(100 000 − 10 000), вознаграждение агента −20 000; 1 шт.
        self::assertSame([-110000, 1, EconomicsLevel::EXTERNAL], [$sb['self_buyout|external']->amountMinor, $sb['self_buyout|external']->quantity, $sb['self_buyout|external']->level]);
        // товар вернулся: себестоимость 1 шт. сторнирована, но контрольный итог себестоимости дня (ОПиУ) прежний
        self::assertSame([40050, -1], [$sb['cost_price']->amountMinor, $sb['cost_price']->quantity]);
        self::assertSame(-120150 + 40050, $day->costPriceMinor);
        // итог самовыкупа: комиссия, логистика, эквайринг − 26 000, СПП +10 000, агент −20 000
        self::assertSame(-36000, $sb['self_buyout|md2']->amountMinor + $sb['self_buyout|external']->amountMinor);
        self::assertSame([], $this->linesByKey($day, self::B, Calc::KEY_SELF_BUYOUT));
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutAboveSoldQuantityIsCappedAndLostGoodsCostGoesToSelfBuyout(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 200000, -2),
            $this->op(self::A, K::COMMISSION, -40000),
        ], [self::A => '100.00'], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 5, 50000, false)]]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        // отмечено 5, продано 2 (WB — штуки со знаком): переносится всё, вознаграждение × 2 / 5
        self::assertSame([-200000, -2], [$sb['sale']->amountMinor, $sb['sale']->quantity]);
        self::assertSame(160000, $sb['self_buyout|md2']->amountMinor);
        // товар не вернулся: себестоимость 2 × 100 уходит из валовой в «Самовыкупы»
        self::assertSame([20000, -2], [$sb['cost_price']->amountMinor, $sb['cost_price']->quantity]);
        self::assertSame([-200000 - 20000 - 20000, 2], [$sb['self_buyout|external']->amountMinor, $sb['self_buyout|external']->quantity]);
        self::assertSame(-20000, $day->costPriceMinor);
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutWithoutSalesOrCostPriceAndRounding(): void
    {
        $c = '0192f0a0-0000-7000-8000-00000000000c';
        $day = $this->calc([
            $this->op(self::A, K::SALE, 100000, 3),
            $this->op(self::A, K::COMMISSION, -10001),
            $this->op(self::B, K::RETURN, -50000, 1),
        ], [], selfBuyouts: [
            self::A => [new SelfBuyoutMark(self::A, 1, 0, true)],
            self::B => [new SelfBuyoutMark(self::B, 2, 1000, true)],
            $c => [new SelfBuyoutMark($c, 1, 1000, true)],
        ]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        // 100 000 / 3 и 10 001 / 3 — до копейки, половина от нуля
        self::assertSame([-33333, 3334], [$sb['sale']->amountMinor, $sb['commission']->amountMinor]);
        self::assertSame(33333 - 3334, $sb['self_buyout|md2']->amountMinor);
        self::assertSame([-33333, 1], [$sb['self_buyout|external']->amountMinor, $sb['self_buyout|external']->quantity]);
        // без себестоимости — строки себестоимости нет
        self::assertArrayNotHasKey('cost_price', $sb);
        // нет продаж в день отметки (только возврат) или нет операций — ничего не переносится
        self::assertSame([], $this->linesByKey($day, self::B, Calc::KEY_SELF_BUYOUT));
        self::assertSame([], $this->linesByKey($day, $c, Calc::KEY_SELF_BUYOUT));
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutOfWholeDayMovesEverySaleAndCoinvestment(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 150000, 1),
            $this->op(self::A, K::COINVESTMENT, 5000),
            $this->op(self::A, K::COMMISSION_BRAND, -1500),
            $this->op(self::A, K::LOGISTICS_TO_LAST_MILE, -2500),
        ], [self::A => '10.00'], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true)]]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        self::assertSame([-150000, -5000, 1500, 2500], [$sb['sale']->amountMinor, $sb['coinvestment']->amountMinor, $sb['commission_brand']->amountMinor, $sb['logistics_to_last_mile']->amountMinor]);
        self::assertSame(-145000, $sb['self_buyout|external']->amountMinor);
        // органическая выручка SKU за день — ноль
        self::assertSame(0, $this->sum($day, self::A, EconomicsLevel::REVENUE));
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutMovesSoldQuantityEvenWhenMoneyShareRoundsToZero(): void
    {
        $day = $this->calc([$this->op(self::A, K::SALE, 1, 3)], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true)]]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        // 1 копейка / 3 → 0, но 1 из 3 штук — самовыкуп
        self::assertSame([0, -1], [$sb['sale']->amountMinor, $sb['sale']->quantity]);
        self::assertSame(1, $sb['self_buyout|external']->quantity);
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutShareOfLargeAmountsDoesNotOverflow(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::SALE, 9_000_000_000_000_000, 99999),
        ], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 100000, SelfBuyoutInput::MAX_AGENT_FEE_MINOR, true)]]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        // продано 99 999 из отмеченных 100 000: продажа целиком, вознаграждение × 99 999 / 100 000
        self::assertSame(-9_000_000_000_000_000, $sb['sale']->amountMinor);
        self::assertSame(-9_000_000_000_000_000 - 9_999_900_000, $sb['self_buyout|external']->amountMinor);
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutTakesUnitShareOfPoolsAllocatedToSku(): void
    {
        $ops = [
            $this->op(self::A, K::SALE, 300000, 3),
            $this->op(self::B, K::SALE, 100000, 1),
            $this->op(null, K::ADS_CPC, -1200),
            $this->op(null, K::SUBSCRIPTION, -400),
            $this->op(null, K::LOGISTICS_TO, -800),
            $this->op(null, K::STORAGE, -400),
        ];
        $ads = ['ads_cpc' => [self::A => '1.00', self::B => '1.00']];
        $stock = [self::A => 1.0, self::B => 1.0];
        $plain = $this->calc($ops, [], $ads, $stock);
        $day = $this->calc($ops, [], $ads, $stock, selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true)]]);

        $pool = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT_POOL);
        // доли A: клики 600, подписка 300 (выручка 3 : 1), логистика 600 (штуки 3 : 1), хранение 200 (остаток 1 : 1);
        // самовыкуп 1 из 3 проданных штук забирает треть каждой — обратной строкой той же статьи и уровня
        self::assertSame([200, EconomicsLevel::MD2], [$pool['ads_cpc']->amountMinor, $pool['ads_cpc']->level]);
        self::assertSame([100, EconomicsLevel::MD2], [$pool[K::SUBSCRIPTION->value]->amountMinor, $pool[K::SUBSCRIPTION->value]->level]);
        self::assertSame([200, EconomicsLevel::MD1], [$pool[K::LOGISTICS_TO->value]->amountMinor, $pool[K::LOGISTICS_TO->value]->level]);
        self::assertSame([67, EconomicsLevel::OVERHEAD], [$pool[Calc::STORAGE_SHARE]->amountMinor, $pool[Calc::STORAGE_SHARE]->level]);
        self::assertSame([-567, EconomicsLevel::MD2], [$pool['self_buyout|md2']->amountMinor, $pool['self_buyout|md2']->level]);
        // СМ3 SKU не меняется переносом пулов: меняется только разбивка затрат
        $costs = fn (DayEconomics $d): int => $this->sum($d, self::A, EconomicsLevel::MD1) + $this->sum($d, self::A, EconomicsLevel::MD2) + $this->sum($d, self::A, EconomicsLevel::OVERHEAD);
        $revenue = fn (DayEconomics $d): int => $this->sum($d, self::A, EconomicsLevel::REVENUE);
        self::assertSame($revenue($plain) + $costs($plain), $revenue($day) + $costs($day));
        self::assertSame($this->sum($plain, self::A, EconomicsLevel::OVERHEAD) + 67, $this->sum($day, self::A, EconomicsLevel::OVERHEAD));
        // у SKU без отметки перенос не появляется, нераспределённое прежнее
        self::assertSame([], $this->linesByKey($day, self::B, Calc::KEY_SELF_BUYOUT_POOL));
        self::assertSame($plain->unallocatedMinor, $day->unallocatedMinor);
        $this->assertBalanced($day);
    }

    public function testSelfBuyoutWithoutSalesTakesNoPoolShare(): void
    {
        $day = $this->calc([
            $this->op(self::A, K::RETURN, -50000, 1),
            $this->op(self::B, K::SALE, 100000, 1),
            $this->op(null, K::STORAGE, -400),
        ], [], [], [self::A => 1.0, self::B => 1.0], [self::A => [new SelfBuyoutMark(self::A, 1, 0, true)]]);

        // у A есть доля хранения, но продаж в день отметки нет: n = 0, переносить нечего
        self::assertSame(-200, $this->sum($day, self::A, EconomicsLevel::OVERHEAD));
        self::assertSame([], $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT_POOL));
        $this->assertBalanced($day);
    }

    public function testSalePriceTakesThatSaleInsteadOfDayAverage(): void
    {
        $day = $this->calc($this->mixedPriceDay(), [self::A => '1147.97'], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true, 39000)]]);

        $sb = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        self::assertSame([-39000, -1], [$sb['sale']->amountMinor, $sb['sale']->quantity]);
        self::assertSame([-13750, -250, 20280, 2536], [$sb['spp']->amountMinor, $sb['coinvestment']->amountMinor, $sb['commission']->amountMinor, $sb['acquiring']->amountMinor]);
        self::assertArrayNotHasKey('logistics_to', $sb, 'логистика другой продажи не переносится');
        self::assertSame([-25000, 1], [$sb['self_buyout|external']->amountMinor, $sb['self_buyout|external']->quantity], 'покупатель заплатил 250 ₽');
        self::assertSame(39000 - 20280 - 2536, $sb['self_buyout|md2']->amountMinor);
        $this->assertBalanced($day);

        $average = $this->linesByKey($this->calc($this->mixedPriceDay(), [], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true)]]), self::A, Calc::KEY_SELF_BUYOUT);
        self::assertSame(-269500, $average['sale']->amountMinor, 'без цены — средняя дня, как раньше');
    }

    public function testReturnOfSameDayDoesNotTouchPricedMark(): void
    {
        // в тот же день вернулся товар другой продажи: его СПП и комиссия — со ссылкой возврата
        $return = [
            $this->op(self::A, K::RETURN, -500000, 1, 'r9'),
            $this->op(self::A, K::SPP, -100000, null, 'r9'),
            $this->op(self::A, K::COMMISSION, 200000, null, 'r9'),
        ];
        $marks = [self::A => [new SelfBuyoutMark(self::A, 1, 0, true, 39000)]];
        $plain = $this->linesByKey($this->calc($this->mixedPriceDay(), selfBuyouts: $marks), self::A, Calc::KEY_SELF_BUYOUT);
        $day = $this->calc([...$this->mixedPriceDay(), ...$return], selfBuyouts: $marks);

        self::assertEquals($plain, $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT));
        self::assertSame(25000, (new SalePrices([...$this->mixedPriceDay(), ...$return]))->buyerPrice(39000));
        $this->assertBalanced($day);
    }

    public function testSaleWithoutQuantityDoesNotJoinPricedMark(): void
    {
        $marks = [self::A => [new SelfBuyoutMark(self::A, 1, 0, true, 39000)]];
        $plain = $this->linesByKey($this->calc($this->mixedPriceDay(), selfBuyouts: $marks), self::A, Calc::KEY_SELF_BUYOUT);
        foreach ([null, 0] as $quantity) {
            $day = $this->calc([...$this->mixedPriceDay(), $this->op(self::A, K::SALE, 700000, $quantity, 'r8'), $this->op(self::A, K::SPP, 90000, null, 'r8')], selfBuyouts: $marks);

            self::assertEquals($plain, $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT));
            $this->assertBalanced($day);
        }
    }

    public function testBuyerPriceOfFormMatchesCalculationWhenDiscountHasOwnReference(): void
    {
        $ops = [$this->op(self::A, K::SALE, 39000, 1, 'r1'), $this->op(self::A, K::SPP, 14000, null, 'r2')];
        $sb = $this->linesByKey($this->calc($ops, selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true, 39000)]]), self::A, Calc::KEY_SELF_BUYOUT);

        self::assertSame([25000, -25000], [(new SalePrices($ops))->buyerPrice(39000), $sb['self_buyout|external']->amountMinor]);
    }

    public function testSalePriceWithoutSuchSaleMovesNothing(): void
    {
        $day = $this->calc([...$this->mixedPriceDay(), $this->op(null, K::STORAGE, -9000)], [self::A => '100.00'], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 5000, false, 39100)]]);

        self::assertSame([], $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT));
        self::assertSame([], $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT_POOL));
    }

    public function testSalePriceSplitsEqualSalesAndIsCappedByThem(): void
    {
        // три продажи по 100,01 ₽ одной операцией и одна дороже; комиссия одинаковых — поровну
        $ops = [
            $this->op(self::A, K::SALE, 30003, 3, 'r1'),
            $this->op(self::A, K::COMMISSION, -1000, null, 'r1'),
            $this->op(self::A, K::SALE, 90000, 1, 'r2'),
            $this->op(self::A, K::COMMISSION, -7000, null, 'r2'),
        ];
        $two = $this->linesByKey($this->calc($ops, selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 2, 0, true, 10001)]]), self::A, Calc::KEY_SELF_BUYOUT);
        self::assertSame([-20002, 667], [$two['sale']->amountMinor, $two['commission']->amountMinor]);

        $five = $this->linesByKey($this->calc($ops, selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 5, 5000, true, 10001)]]), self::A, Calc::KEY_SELF_BUYOUT);
        self::assertSame([-30003, -3, 1000], [$five['sale']->amountMinor, $five['sale']->quantity, $five['commission']->amountMinor]);
        self::assertSame(-30003 - 3000, $five['self_buyout|external']->amountMinor, 'вознаграждение × 3 / 5');
    }

    public function testMarksWithDifferentPricesOfOneDayMoveWholeDayExactlyOnce(): void
    {
        // нечётные суммы без ссылки и пул: две половины с округлением не должны дать лишнюю копейку
        $day = $this->calc([...$this->mixedPriceDay(), $this->op(null, K::STORAGE, -9001)], [self::A => '100.00'], selfBuyouts: [self::A => [
            new SelfBuyoutMark(self::A, 1, 1000, true, 39000), new SelfBuyoutMark(self::A, 1, 0, false, 500000),
        ]]);

        $sums = $quantity = [];
        foreach ($day->lines as $line) {
            if (self::A === $line->listingId) {
                $name = Calc::SELF_BUYOUT === $line->measure ? $line->measure.'|'.$line->level->value : $line->measure;
                $sums[$name] = ($sums[$name] ?? 0) + $line->amountMinor;
                $quantity[$name] = ($quantity[$name] ?? 0) + (int) $line->quantity;
            }
        }
        foreach (['sale', 'spp', 'coinvestment', 'commission', 'logistics_to', 'acquiring', 'storage_share', 'cost_price'] as $measure) {
            self::assertSame(0, $sums[$measure], $measure.' перенесён целиком и один раз');
        }
        // оплачено 250,00 + 2 419,05; вознаграждение 10 ₽; не вернулась одна штука за 100 ₽
        self::assertSame([-25000 - 241905 - 1000 - 10000, 2], [$sums['self_buyout|external'], $quantity['self_buyout|external']]);
        $this->assertBalanced($day);
    }

    /** Цель меняет только статью: суммы переноса и итоги дня те же. */
    public function testGoodsReturnMarkMovesSameAmountsUnderOwnKeys(): void
    {
        $ops = [...$this->mixedPriceDay(), $this->op(null, K::STORAGE, -9001)];
        $calc = fn (SelfBuyoutPurpose $purpose): DayEconomics => $this->calc($ops, [self::A => '100.00'], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 1000, true, purpose: $purpose)]]);
        $amounts = static fn (array $lines): array => array_map(static fn ($line): array => [$line->amountMinor, $line->quantity], $lines);
        $promotion = $calc(SelfBuyoutPurpose::PROMOTION);
        $return = $calc(SelfBuyoutPurpose::GOODS_RETURN);

        foreach ([[Calc::KEY_SELF_BUYOUT, Calc::KEY_GOODS_RETURN], [Calc::KEY_SELF_BUYOUT_POOL, Calc::KEY_GOODS_RETURN_POOL]] as [$promo, $own]) {
            self::assertNotSame([], $this->linesByKey($promotion, self::A, $promo));
            self::assertSame($amounts($this->linesByKey($promotion, self::A, $promo)), $amounts($this->linesByKey($return, self::A, $own)));
            self::assertSame([], $this->linesByKey($return, self::A, $promo));
        }
        $this->assertBalanced($return);
    }

    #[TestWith([null])]
    #[TestWith([10001])]
    public function testMarksOfBothPurposesShareSalesWithoutOverlap(?int $price): void
    {
        // три одинаковые продажи, комиссия не делится на три нацело; отмечено 2 + 2 — больше, чем продано
        $ops = [$this->op(self::A, K::SALE, 30003, 3, 'r1'), $this->op(self::A, K::COMMISSION, -1000, null, 'r1')];
        $day = $this->calc($ops, selfBuyouts: [self::A => [
            new SelfBuyoutMark(self::A, 2, 0, true, $price), new SelfBuyoutMark(self::A, 2, 0, true, $price, SelfBuyoutPurpose::GOODS_RETURN),
        ]]);
        $promo = $this->linesByKey($day, self::A, Calc::KEY_SELF_BUYOUT);
        $return = $this->linesByKey($day, self::A, Calc::KEY_GOODS_RETURN);

        self::assertSame([-2, -1], [$promo['sale']->quantity, $return['sale']->quantity]);
        self::assertSame([-20002, -10001], [$promo['sale']->amountMinor, $return['sale']->amountMinor]);
        self::assertSame(1000, $promo['commission']->amountMinor + $return['commission']->amountMinor, 'комиссия перенесена один раз');
        $this->assertBalanced($day);
    }

    public function testOperationSharedByTwoPricesIsSplitByUnits(): void
    {
        // одно отправление: 1 шт. по 390 ₽ и 1 шт. по 500 ₽, комиссия общая
        $sb = $this->linesByKey($this->calc([
            $this->op(self::A, K::SALE, 39000, 1, 'r1'),
            $this->op(self::A, K::SALE, 50000, 1, 'r1'),
            $this->op(self::A, K::COMMISSION, -2001, null, 'r1'),
        ], selfBuyouts: [self::A => [new SelfBuyoutMark(self::A, 1, 0, true, 39000)]]), self::A, Calc::KEY_SELF_BUYOUT);

        self::assertSame([-39000, 1001], [$sb['sale']->amountMinor, $sb['commission']->amountMinor]);
    }

    /**
     * @param list<OperationRecord>                $ops
     * @param array<string, string>                $prices
     * @param array<string, array<string, string>> $ads
     * @param array<string, float>                 $stock
     * @param array<string, list<SelfBuyoutMark>>  $selfBuyouts
     */
    private function calc(array $ops, array $prices = [], array $ads = [], array $stock = [], array $selfBuyouts = []): DayEconomics
    {
        return (new Calc())->calculate($ops, $prices, $ads, $stock, $selfBuyouts);
    }

    private function op(?string $listing, K $kind, int $amount, ?int $qty = null, string ...$refs): OperationRecord
    {
        return new OperationRecord($listing, $kind, 'test:'.$kind->value, $amount, 'RUB', $qty, array_values($refs));
    }

    /** @return list<OperationRecord> день из прода: выкуп за 390 ₽ и обычная продажа за 5 000 ₽ */
    private function mixedPriceDay(): array
    {
        return [
            $this->op(self::A, K::SALE, 39000, 1, 'r1'),
            $this->op(self::A, K::SPP, 13750, null, 'r1'),
            $this->op(self::A, K::COINVESTMENT, 250, null, 'r1'),
            $this->op(self::A, K::COMMISSION, -20280, null, 'r1'),
            $this->op(self::A, K::SALE, 500000, 1, 'r2'),
            $this->op(self::A, K::SPP, 255676, null, 'r2'),
            $this->op(self::A, K::COINVESTMENT, 2419, null, 'r2'),
            $this->op(self::A, K::COMMISSION, -260000, null, 'r2'),
            $this->op(self::A, K::LOGISTICS_TO, -12400, null, 'r2'),
            // эквайринг приходит со своей ссылкой: продажа неизвестна — делится по штукам
            $this->op(self::A, K::ACQUIRING, -5071, null, 'r3'),
        ];
    }

    private function assertBalanced(DayEconomics $day): void
    {
        $sum = 0;
        foreach ($day->lines as $line) {
            if (!\in_array($line->level, [EconomicsLevel::COST_PRICE, EconomicsLevel::INFO, EconomicsLevel::EXTERNAL], true)) {
                $sum += $line->amountMinor;
            }
        }
        self::assertSame($day->canonMinor, $sum, 'Σ строк витрины = Σ канона');
    }

    /** @return array<string, int> */
    private function byLevel(DayEconomics $day, ?string $listing): array
    {
        $sums = [];
        foreach (EconomicsLevel::cases() as $level) {
            $sums[$level->value] = $this->sum($day, $listing, $level);
        }

        return $sums;
    }

    private function sum(DayEconomics $day, ?string $listing, EconomicsLevel $level): int
    {
        $sum = 0;
        foreach ($day->lines as $line) {
            if ($line->listingId === $listing && $line->level === $level) {
                $sum += $line->amountMinor;
            }
        }

        return $sum;
    }

    /**
     * Строки ключа листинга по показателю; `self_buyout` — с уровнем через «|».
     *
     * @return array<string, \App\MarketplaceEconomics\Domain\EconomicsLine>
     */
    private function linesByKey(DayEconomics $day, string $listing, string $key): array
    {
        $lines = [];
        foreach ($day->lines as $line) {
            if ($line->listingId === $listing && $line->allocationKey === $key) {
                $name = Calc::SELF_BUYOUT === $line->measure ? $line->measure.'|'.$line->level->value : $line->measure;
                self::assertArrayNotHasKey($name, $lines, 'одна строка на показатель');
                $lines[$name] = $line;
            }
        }

        return $lines;
    }

    private function lineByKey(DayEconomics $day, string $listing, string $key): ?\App\MarketplaceEconomics\Domain\EconomicsLine
    {
        foreach ($day->lines as $line) {
            if ($line->listingId === $listing && $line->allocationKey === $key) {
                return $line;
            }
        }

        return null;
    }

    private function line(DayEconomics $day, string $listing, string $measure): ?\App\MarketplaceEconomics\Domain\EconomicsLine
    {
        foreach ($day->lines as $line) {
            if ($line->listingId === $listing && $line->measure === $measure) {
                return $line;
            }
        }

        return null;
    }
}
