<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceAnalytics;

use App\Company\Entity\Company;
use App\Company\Enum\TaxRegime;
use App\Company\Enum\VatMode;
use App\Marketplace\Entity\MarketplaceCost;
use App\Marketplace\Entity\MarketplaceCostCategory;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Entity\MarketplaceReturn;
use App\Marketplace\Enum\MarketplaceCostOperationType;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceAnalytics\Infrastructure\Query\UnitExtendedQuery;
use App\MarketplaceAnalytics\Infrastructure\Query\WidgetSummaryQuery;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyTaxProfileBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Builders\Marketplace\MarketplaceSaleBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;

final class UnitExtendedVatTest extends IntegrationTestCase
{
    private Company $company;
    private MarketplaceListing $ozon;
    private MarketplaceListing $wb;
    private int $number = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = CompanyBuilder::aCompany()->withIndex(841)->build();
        $this->ozon = $this->listing(8411, MarketplaceType::OZON);
        $this->wb = $this->listing(8412, MarketplaceType::WILDBERRIES);
        $owner = $this->company->getUser();
        self::assertNotNull($owner);
        foreach ([$owner, $this->company, $this->ozon, $this->wb] as $entity) {
            $this->em->persist($entity);
        }
    }

    public function testVatFromRevenueWithSppNetOfReturnsReducesProfit(): void
    {
        $this->profile(TaxRegime::USN, VatMode::USN_5);
        // Ozon: ноябрьский формат (СПП внутри sale_amount) и декабрьский — база одна, sale_price
        $this->sale($this->ozon, '2026-11-10', '1000.00', '1000.00', self::ozonRaw('600.00', '1000.00', '-400.00'));
        $this->sale($this->ozon, '2026-12-02', '7000.00', '7000.00', self::ozonRaw('3534.29', '3569.63', null));
        $this->refund($this->ozon, '2026-12-03', '1000.00', self::ozonRaw('-600.00', '-620.00', null));
        // WB: total_revenue продажи — уже с СПП; возврат — retailAmount строки отчёта (оба имени поля)
        $this->sale($this->wb, '2026-11-10', '2000.00', '1500.00', ['retailAmount' => 1500]);
        $this->refund($this->wb, '2026-11-11', '1000.00', ['retailAmount' => '700.00']);
        $this->refund($this->wb, '2026-11-12', '1000.00', ['retailAmount' => ' ', 'retail_amount' => 50]);

        $result = $this->report('2026-11-01', '2026-12-31');
        $ozon = $this->row($result, $this->ozon);
        $wb = $this->row($result, $this->wb);

        self::assertSame(3534.29, $ozon['revenueWithSpp']);
        // по дням: 600 → 28,57; 3534,29 → 168,30; −600 → −28,57
        self::assertSame(168.3, $ozon['vat']);
        self::assertSame(6831.7, $ozon['profit']);
        self::assertSame(750.0, $wb['revenueWithSpp']);
        // 1500 → 71,43; −700 → −33,33; −50 → −2,38
        self::assertSame(35.72, $wb['vat']);
        self::assertSame(-35.72, $wb['profit']);
        self::assertSame('D', $wb['abcProfit']);

        self::assertSame(4284.29, $result['totals']['revenueWithSpp']);
        self::assertSame(204.02, $result['totals']['vat']);
        self::assertSame(6795.98, $result['totals']['profit']);
        self::assertSame(0, $result['totals']['sppMissingRows']);

        // оба листинга без тегов — свод равен «Итого»
        self::assertSame(4284.29, $result['tagSummary'][0]['revenueWithSpp']);
        self::assertSame(204.02, $result['tagSummary'][0]['vat']);
        self::assertSame(6795.98, $result['tagSummary'][0]['profit']);

        $widgets = $this->widgets('2026-11-01', '2026-12-31');
        self::assertSame(-204.02, $widgets['vat']);
        self::assertSame(6795.98, $widgets['profit']);
        // под фильтром тегов — только листинги набора
        $filtered = $this->widgets('2026-11-01', '2026-12-31', [$this->wb->getId()]);
        self::assertSame(-35.72, $filtered['vat']);
        self::assertSame(-35.72, $filtered['profit']);
    }

    public function testRateFollowsTaxProfileOfEachMonth(): void
    {
        $this->profile(TaxRegime::USN, VatMode::EXEMPT);
        $this->profile(TaxRegime::USN, VatMode::USN_5, '2026-10-01');
        $this->profile(TaxRegime::OSNO, VatMode::GENERAL, '2026-11-01');
        foreach (['2026-09-30', '2026-10-01', '2026-11-01'] as $day) {
            $this->sale($this->wb, $day, '1220.00', '1220.00', null);
        }

        // сентябрь 0; октябрь 1220 × 5/105 = 58,10; ноябрь 1220 × 22/122 = 220
        self::assertSame(278.1, $this->report('2026-09-01', '2026-11-30')['totals']['vat']);
        self::assertSame(-278.1, $this->widgets('2026-09-01', '2026-11-30')['vat']);
    }

    public function testWithoutVatProfitIsUnchanged(): void
    {
        $this->sale($this->wb, '2026-11-10', '1000.00', '800.00', null);

        $totals = $this->report('2026-11-01', '2026-11-30')['totals'];

        self::assertSame(800.0, $totals['revenueWithSpp']);
        self::assertSame(0.0, $totals['vat']);
        self::assertSame(1000.0, $totals['profit']);
        self::assertSame(1000.0, $this->widgets('2026-11-01', '2026-11-30')['profit']);
    }

    public function testFullyBoughtOutDayRemovesOnlyKnownPrices(): void
    {
        $day = '2026-08-10';
        $this->sale($this->ozon, $day, '1000.00', '1000.00', self::ozonRaw('840.00', '1000.00', null), '100.00');
        $this->sale($this->ozon, $day, '1000.00', '1000.00', null);
        $this->em->flush();
        $date = new \DateTimeImmutable($day);
        $id = (string) $this->company->getId();
        $listing = (string) $this->ozon->getId();
        $facade = self::getContainer()->get(\App\Marketplace\Facade\MarketplaceFacade::class);
        $sales = $facade->getSalesAggregatesByListing($id, null, $date, $date);
        $prices = $facade->getRevenueWithSppByListing($id, null, $date, $date, ['2026-08' => 20], [$listing]);
        $transfer = new \App\MarketplaceAnalytics\Infrastructure\Query\UnitBuyouts();
        $transfer->add([$day => new \App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout(
            2, 200000, 168000, 28000, 20000, 0, 0, 0, 0, 20000, 20000,
        )], $sales[$listing], $prices[$listing]);
        self::assertSame([10000, 1.0, 84000, 14000, 20000], [
            $transfer->costPrice, $transfer->costQuantity, $transfer->buyerPrice, $transfer->vat, $transfer->expense,
        ]);
        self::assertSame(20000, array_sum(array_column($transfer->expenseParts(), 'amount')));
    }

    public function testRowsWithoutSppPriceAreReportedInsteadOfGuessed(): void
    {
        $this->profile(TaxRegime::USN, VatMode::USN_5);
        // строка формата v3: цены с СПП нет
        $this->sale($this->ozon, '2026-08-10', '1000.00', '1000.00', ['accruals_for_sale' => 1000]);
        $this->sale($this->wb, '2026-08-10', '1050.00', '1050.00', null);
        // возврат WB с нечисловой ценой и продажа, где 0 — отсутствие цены; явный 0 — известная цена
        $this->refund($this->wb, '2026-08-11', '100.00', ['retailAmount' => '—']);
        $this->sale($this->wb, '2026-08-12', '100.00', '0.00', ['retailAmount' => '']);
        $this->sale($this->wb, '2026-08-13', '100.00', '0.00', ['retailAmount' => 0]);

        $result = $this->report('2026-08-01', '2026-08-31');
        $ozon = $this->row($result, $this->ozon);
        $wb = $this->row($result, $this->wb);

        self::assertNull($ozon['revenueWithSpp']);
        self::assertNull($ozon['vat']);
        self::assertSame(1000.0, $ozon['profit']);
        self::assertSame(1050.0, $wb['revenueWithSpp']);
        self::assertSame(50.0, $wb['vat']);
        self::assertSame(2, $wb['sppMissingRows']);
        self::assertSame(3, $result['totals']['sppMissingRows']);
        self::assertSame(3, $result['totals']['vatMissingRows']);
        self::assertSame(50.0, $result['totals']['vat']);

        $widgets = $this->widgets('2026-08-01', '2026-08-31');
        self::assertTrue($widgets['vatPayer']);
        self::assertSame(3, $widgets['vatMissingRows']);
        self::assertSame($result['totals']['profit'], $widgets['profit']);
    }

    public function testTotalIsUnknownWhenNoOperationHasSppPriceEvenWithIdleListing(): void
    {
        // компания без НДС: выручка с СПП неизвестна, но НДС — точный ноль
        $this->sale($this->ozon, '2026-08-10', '1000.00', '1000.00', null);
        $category = (new MarketplaceCostCategory(Uuid::uuid4()->toString(), $this->company, MarketplaceType::WILDBERRIES))
            ->setCode('wb_storage')->setName('Хранение');
        $this->em->persist($category);
        $this->em->persist((new MarketplaceCost(Uuid::uuid4()->toString(), $this->company, MarketplaceType::WILDBERRIES, $category))
            ->setListing($this->wb)->setAmount('10.00')->setCostDate(new \DateTimeImmutable('2026-08-10'))
            ->setOperationType(MarketplaceCostOperationType::CHARGE));

        $result = $this->report('2026-08-01', '2026-08-31');

        self::assertSame(0.0, $this->row($result, $this->wb)['revenueWithSpp']);
        self::assertSame(0.0, $this->row($result, $this->ozon)['vat']);
        self::assertNull($result['totals']['revenueWithSpp']);
        self::assertNull($result['tagSummary'][0]['revenueWithSpp']);
        self::assertSame(1, $result['totals']['sppMissingRows']);
        self::assertSame(0, $result['totals']['vatMissingRows']);
        self::assertSame(0.0, $this->report('2026-07-01', '2026-07-31')['totals']['revenueWithSpp']);
    }

    /** @return array<string, mixed> */
    private function report(string $from, string $to): array
    {
        $this->em->flush();

        return self::getContainer()->get(UnitExtendedQuery::class)
            ->execute((string) $this->company->getId(), null, $from, $to, withTagSummary: true);
    }

    /**
     * @param list<string>|null $listingIds
     *
     * @return array<string, mixed>
     */
    private function widgets(string $from, string $to, ?array $listingIds = null): array
    {
        return self::getContainer()->get(WidgetSummaryQuery::class)
            ->getSummary((string) $this->company->getId(), null, new \DateTimeImmutable($from), new \DateTimeImmutable($to), $listingIds);
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function row(array $result, MarketplaceListing $listing): array
    {
        return array_column($result['items'], null, 'listingId')[$listing->getId()];
    }

    /** @return array<string, mixed> */
    private static function ozonRaw(string $salePrice, string $saleAmount, ?string $saleCommission): array
    {
        return ['commission' => [
            'sale_price' => ['amount' => $salePrice, 'currency' => 'RUB'],
            'sale_amount' => ['amount' => $saleAmount, 'currency' => 'RUB'],
            'sale_commission' => null === $saleCommission ? null : ['amount' => $saleCommission, 'currency' => 'RUB'],
        ]];
    }

    private function listing(int $index, MarketplaceType $marketplace): MarketplaceListing
    {
        return MarketplaceListingBuilder::aListing()->withIndex($index)->forCompany($this->company)
            ->withMarketplace($marketplace)->withMarketplaceSku('VAT-'.$index)->build();
    }

    private function profile(TaxRegime $regime, VatMode $vatMode, ?string $validFrom = null): void
    {
        $this->em->persist(CompanyTaxProfileBuilder::aProfile()->withId(Uuid::uuid7()->toString())
            ->forCompany((string) $this->company->getId())->with($regime, $vatMode)->validFrom($validFrom)->build());
    }

    /** @param array<string, mixed>|null $raw */
    private function sale(MarketplaceListing $listing, string $day, string $price, string $totalRevenue, ?array $raw, ?string $costPrice = null): void
    {
        $sale = MarketplaceSaleBuilder::aSale()->withIndex(8410 + ++$this->number)->forCompany($this->company)->forListing($listing)
            ->withMarketplace($listing->getMarketplace())->withExternalOrderId('VAT-SALE-'.$this->number)
            ->withSaleDate(new \DateTimeImmutable($day))->withQuantity(1)->withPricePerUnit($price)->withTotalRevenue($totalRevenue)
            ->withCostPrice($costPrice)->build();
        $sale->setRawData($raw);
        $this->em->persist($sale);
    }

    /** @param array<string, mixed>|null $raw */
    private function refund(MarketplaceListing $listing, string $day, string $amount, ?array $raw): void
    {
        $return = new MarketplaceReturn(Uuid::uuid4()->toString(), $this->company, $listing, $listing->getMarketplace());
        $return->setExternalReturnId('VAT-RETURN-'.++$this->number);
        $return->setReturnDate(new \DateTimeImmutable($day));
        $return->setRefundAmount($amount);
        $return->setQuantity(1);
        $return->setRawData($raw);
        $this->em->persist($return);
    }
}
