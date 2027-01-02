<?php

declare(strict_types=1);

namespace App\Tests\Unit\MarketplaceWb;

use App\MarketplaceOperations\Enum\CascadeLevel;
use App\MarketplaceOperations\Enum\OperationKind;
use App\MarketplaceWb\Domain\SalesReportTranslator;
use App\MarketplaceWb\Domain\WbComponent;
use App\MarketplaceWb\Domain\WbSourceTypeSeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SalesReportTranslatorTest extends TestCase
{
    public function testSaleSplitsIntoRevenueCommissionAcquiringAndSppAndAddsUpToForPay(): void
    {
        $components = $this->translate($this->sale());

        self::assertSame([
            'wb:field:sale' => [200000, 'sale'],
            'wb:calc:spp' => [70000, 'spp'],
            'wb:field:acquiringFee' => [-3000, 'acquiring'],
            'wb:calc:commission' => [-47000, 'commission'],
        ], $this->summary($components));
        self::assertSame(150000, $this->total($components), 'итог строки = forPay');
        self::assertSame(['123', '42', 2], [$components[0]->nmId, $components[0]->size, $components[0]->quantity]);
    }

    public function testReturnHasOppositeSigns(): void
    {
        $components = $this->translate(['docTypeName' => 'Возврат', 'sellerOperName' => 'Возврат'] + $this->sale());

        self::assertSame([200000, -47000 * -1, 3000], [-$this->amount($components, 'wb:field:return'), $this->amount($components, 'wb:calc:commission'), $this->amount($components, 'wb:field:acquiringFee')]);
        self::assertSame(OperationKind::RETURN, $components[0]->kind);
        self::assertSame(-150000, $this->total($components));
    }

    public function testAcquiringCorrectionGivesNoFalseCommission(): void
    {
        $components = $this->translate($this->row(['docTypeName' => 'Продажа', 'sellerOperName' => 'Корректировка эквайринга', 'forPay' => '46.08', 'acquiringFee' => '-46.08']));

        self::assertSame(['wb:field:acquiringFee' => [4608, 'acquiring']], $this->summary($components));
        self::assertSame(4608, $this->total($components));
    }

    public function testPayoutWithoutRevenueWaitsForDecision(): void
    {
        $components = $this->translate($this->row(['docTypeName' => 'Продажа', 'sellerOperName' => 'Добровольная компенсация при возврате', 'forPay' => '300']));

        self::assertSame(['wb:payout:добровольная компенсация при возврате' => [30000, null]], $this->summary($components));
    }

    public function testCostFieldsKeepSourceSign(): void
    {
        $components = $this->translate($this->row([
            'sellerOperName' => 'Доставка', 'deliveryService' => '95.50', 'returnAmount' => 1,
            'paidStorage' => '-1.20', 'penalty' => '100', 'rebillLogisticCost' => '5.99', 'paidAcceptance' => '10',
            'cashbackAmount' => '25', 'cashbackDiscount' => '7', 'cashbackCommissionChange' => '3', 'additionalPayment' => '11',
        ]));

        self::assertSame([
            'wb:field:deliveryService:return' => [-9550, 'logistics_back'],
            'wb:field:paidStorage' => [120, 'storage'],
            'wb:field:penalty' => [-10000, 'fine'],
            'wb:field:rebillLogisticCost' => [-599, null],
            'wb:field:paidAcceptance' => [-1000, null],
            'wb:field:cashbackAmount' => [-2500, 'promo_reviews'],
            'wb:field:cashbackCommissionChange' => [-300, null],
            'wb:field:cashbackDiscount' => [700, 'compensation'],
            'wb:field:additionalPayment' => [1100, 'compensation'],
        ], $this->summary($components));
    }

    public function testDeliveryWithoutReturnIsLogisticsTo(): void
    {
        self::assertSame(['wb:field:deliveryService' => [-9550, 'logistics_to']], $this->summary($this->translate($this->row(['sellerOperName' => 'Доставка', 'deliveryService' => '95.50']))));
    }

    public function testPvzRewardCountsOnlyOnPvzRows(): void
    {
        self::assertSame(['wb:field:ppvzReward' => [-712, null]], $this->summary($this->translate($this->row(['docTypeName' => 'Продажа', 'sellerOperName' => 'Возмещение за выдачу и возврат товаров на ПВЗ', 'ppvzReward' => '7.1234']))));
        self::assertArrayNotHasKey('wb:field:ppvzReward', $this->summary($this->translate(['ppvzReward' => '90'] + $this->sale())), 'в продаже — внутри комиссии');
    }

    public function testDeductionReasonDropsDocumentNumberAndMonth(): void
    {
        $promo = $this->translate($this->row(['sellerOperName' => 'Удержание', 'deduction' => '24000', 'bonusTypeName' => 'Оказание услуг «WB Продвижение», документ №319926569']));
        $disposal = $this->translate($this->row(['sellerOperName' => 'Удержание', 'deduction' => '88', 'bonusTypeName' => 'Отчет об утилизированном товаре (по складу) за октябрь 2026, документ №323731043']));

        self::assertSame(['wb:deduction:Оказание услуг «WB Продвижение»' => [-2400000, null]], $this->summary($promo));
        self::assertSame(['wb:deduction:Отчет об утилизированном товаре (по складу)' => [-8800, null]], $this->summary($disposal));
        self::assertSame(OperationKind::ADS_SETTLEMENT, WbSourceTypeSeed::kind('wb:deduction:Оказание услуг «WB Продвижение»'));
        self::assertSame(CascadeLevel::INFO, OperationKind::ADS_SETTLEMENT->level(), 'реклама в каноне — из wb.ads.daily (W6)');
        self::assertSame(OperationKind::DISPOSAL, WbSourceTypeSeed::kind('wb:deduction:Отчет об утилизированном товаре (по складу)'));
        self::assertNull(WbSourceTypeSeed::kind('wb:field:paidAcceptance'), '❓ — решает администратор');
    }

    public function testEmptyRowGivesNothingAndEmptySizeIsUnknown(): void
    {
        self::assertSame([], $this->translate($this->row(['sellerOperName' => 'Хранение'])));
        self::assertSame('UNKNOWN', $this->translate(['techSize' => ''] + $this->sale())[0]->size);
    }

    /**
     * Деньги, которые правила не читают, обязаны попасть на экран решений, а не потеряться.
     *
     * @param array<string, mixed> $fields
     * @param array<string, array{int, string|null}> $expected
     */
    #[DataProvider('unreadMoney')]
    public function testUnreadMoneyWaitsForTranslatorFix(array $fields, array $expected): void
    {
        self::assertSame($expected, $this->summary($this->translate($this->row($fields))));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array<string, array{int, string|null}>}>
     */
    public static function unreadMoney(): iterable
    {
        yield 'известное поле без правила' => [['sellerOperName' => 'Удержание', 'paymentSchedule' => '12.30'], ['wb:unread:paymentSchedule' => [1230, null]]];
        yield 'поле, которого раньше не было' => [['sellerOperName' => 'Хранение', 'paidStorage' => '5', 'ecoFee' => '-7.1'], ['wb:field:paidStorage' => [-500, 'storage'], 'wb:unread:ecoFee' => [-710, null]]];
        yield 'новый тип документа с выплатой' => [['docTypeName' => 'Сторно', 'forPay' => '40', 'acquiringFee' => '2'], ['wb:unread:docTypeName:сторно' => [4200, null]]];
        yield 'новый тип документа только с выручкой' => [['docTypeName' => 'Сторно', 'quantity' => 2, 'retailPriceWithDisc' => '10'], ['wb:unread:docTypeName:сторно' => [2000, null]]];
        yield 'вознаграждение ПВЗ под новым названием операции' => [['docTypeName' => 'Продажа', 'sellerOperName' => 'Выдача на ПВЗ', 'ppvzReward' => '7'], ['wb:unread:ppvzReward' => [700, null]]];
        yield 'вознаграждение ПВЗ внутри выплаты второй раз не считается' => [['docTypeName' => 'Продажа', 'sellerOperName' => 'Компенсация', 'forPay' => '300', 'ppvzReward' => '7'], ['wb:payout:компенсация' => [30000, null]]];
        yield 'выплата и эквайринг нового типа документа гасят друг друга' => [['docTypeName' => 'Сторно', 'forPay' => '40', 'acquiringFee' => '-40', 'ppvzReward' => '7'], ['wb:unread:docTypeName:сторно' => [4000, null]]];
        yield 'нулевые, текстовые и похожие на номер значения — не деньги' => [['ecoFee' => '0.00', 'newName' => 'текст', 'newDate' => '2027-01-02', 'newId' => '4816449982144', 'newPercent' => 5.5], []];
        yield 'номера и расчётные поля WB уже разобраны' => [['stickerId' => '61005521440', 'kiz' => '352007', 'vw' => '470', 'vwNds' => '94', 'ppvzSalesCommission' => '3', 'retailPrice' => '100'], []];
    }

    /**
     * @return array<string, mixed>
     */
    private function sale(): array
    {
        return $this->row([
            'docTypeName' => 'Продажа', 'sellerOperName' => 'Продажа', 'nmId' => 123, 'techSize' => '42', 'quantity' => 2,
            'retailPriceWithDisc' => '1000', 'retailAmount' => '1300', 'forPay' => '1500', 'acquiringFee' => '30',
            'ppvzReward' => '0', 'vw' => '470',
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function row(array $fields): array
    {
        return $fields + ['docTypeName' => '', 'currency' => 'RUB', 'quantity' => 0, 'nmId' => 0, 'techSize' => '', 'rrdId' => 1];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return list<WbComponent>
     */
    private function translate(array $row): array
    {
        return (new SalesReportTranslator())->translate('wb:sales-report.daily:1', $row);
    }

    /**
     * @param list<WbComponent> $components
     *
     * @return array<string, array{int, string|null}>
     */
    private function summary(array $components): array
    {
        $summary = [];
        foreach ($components as $c) {
            $summary[$c->sourceType] = [$c->amount->amountMinor(), $c->kind?->value];
        }

        return $summary;
    }

    /**
     * @param list<WbComponent> $components
     */
    private function amount(array $components, string $sourceType): int
    {
        return $this->summary($components)[$sourceType][0];
    }

    /**
     * @param list<WbComponent> $components
     */
    private function total(array $components): int
    {
        return array_sum(array_map(static fn (WbComponent $c): int => SalesReportTranslator::isInformational($c) ? 0 : $c->amount->amountMinor(), $components));
    }
}
