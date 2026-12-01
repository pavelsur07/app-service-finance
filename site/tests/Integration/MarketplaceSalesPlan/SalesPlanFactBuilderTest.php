<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceSalesPlan;

use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Facade\ListingTagFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceOrders\Application\DTO\OrderCohortRow;
use App\MarketplaceOrders\Application\DTO\OrdersCoverage;
use App\MarketplaceOrders\Application\DTO\OrdersGap;
use App\MarketplaceOrders\Facade\MarketplaceOrdersFacadeInterface;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactReport;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanFactBuilder;
use App\MarketplaceSalesPlan\Domain\PlanFactCell;
use App\MarketplaceSalesPlan\Infrastructure\Query\SalesPlanQuery;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingTagBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Clock\MockClock;

final class SalesPlanFactBuilderTest extends IntegrationTestCase
{
    private const COMPANY = '11111111-1111-1111-1111-000000005101';
    private const OTHER = '11111111-1111-1111-1111-000000005102';
    private const L1 = '33333333-3333-3333-3333-000000005101'; // Ozon 1001, план
    private const L2 = '33333333-3333-3333-3333-000000005102'; // WB 2002 M, план, себестоимость
    private const L3 = '33333333-3333-3333-3333-000000005103'; // WB 2002 L
    private const L4 = '33333333-3333-3333-3333-000000005104'; // Ozon 1004, факт без плана
    private const FOREIGN = '33333333-3333-3333-3333-000000005109';
    private const TAG = '44444444-4444-4444-4444-000000005101';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    public function testWeekOnMonthBoundaryEqualsSumOfItsDays(): void
    {
        $days = $this->report('2026-11-30', '2026-12-06', 'day');
        $week = $this->report('2026-11-30', '2026-12-06', 'week');

        self::assertCount(7, $days->rows);
        self::assertCount(1, $week->rows);
        self::assertEquals(self::sum($days->rows), $week->rows[0]->cell);
        self::assertSame(['2026-11-30', '2026-12-06'], [$week->rows[0]->from, $week->rows[0]->to]);
        self::assertSame(6, $week->total->plan->qty);
        self::assertSame(9, $week->total->fact->qty, 'все когорты периода, в том числе без листинга');
        self::assertSame(5_320_00, $week->total->fact->amountMinor);
        self::assertSame([7, 1, 1], [$week->total->orderedQty, $week->total->inTransitQty, $week->total->cancelledQty], 'справочно Ozon');
    }

    public function testMonthEqualsSumOfDaysAndTotalIsSumOfRows(): void
    {
        $months = $this->report('2026-11-01', '2026-12-31', 'month');
        $november = $this->report('2026-11-01', '2026-11-30', 'day');

        self::assertSame(['ноябрь 2026', 'декабрь 2026'], array_map(static fn (SalesPlanFactRow $r): string => $r->label, $months->rows));
        self::assertEquals(self::sum($november->rows), $months->rows[0]->cell);
        self::assertEquals(self::sum($months->rows), $months->total);
        self::assertSame(['ozon' => '2026-11-01', 'wildberries' => '2026-11-15'], $months->factSince);
        self::assertTrue($november->rows[13]->beforeFact, '14.11 — факта WB ещё нет');
        self::assertFalse($november->rows[14]->beforeFact);
    }

    public function testListingsViewKeepsEveryFactRowAndMatchesDynamicsTotal(): void
    {
        $report = $this->report('2026-11-30', '2026-12-06', 'day', 'listings');
        $rows = [];
        foreach ($report->rows as $row) {
            $rows[$row->listingId ?? 'none:'.$row->channel] = [$row->cell->plan->qty, $row->cell->fact->qty, $row->outOfPlan, $row->withoutListing];
        }

        self::assertSame([
            self::L1 => [5, 3, false, false],
            self::L2 => [1, 3, false, false],
            self::L4 => [0, 1, true, false],
            'none:ozon' => [0, 1, false, true],
            'none:wildberries' => [0, 1, false, true],
        ], $rows, 'листинг с фактом без плана — «Вне плана», SKU и размер без листинга — «Без листинга»');
        self::assertEquals(self::sum($report->rows), $report->total);
        self::assertEquals($this->report('2026-11-30', '2026-12-06', 'day')->total, $report->total, 'итог одинаков в обоих видах');

        $early = [];
        foreach ($this->report('2026-11-01', '2026-12-06', 'day', 'listings')->rows as $row) {
            $early[$row->listingId ?? 'none:'.$row->channel] = $row->beforeFact;
        }
        self::assertSame([self::L1 => false, self::L2 => true, self::L4 => false, 'none:ozon' => false, 'none:wildberries' => true], $early, 'товар сверяется с началом факта своего маркетплейса');
    }

    public function testFactCostIsSoldTimesCostOnOrderDay(): void
    {
        $report = $this->report('2026-11-30', '2026-12-06', 'day', 'listings');
        $byId = [];
        foreach ($report->rows as $row) {
            $byId[$row->listingId ?? 'none:'.$row->channel] = $row;
        }

        self::assertSame(250_00 + 2 * 300_00, $byId[self::L2]->cell->fact->costMinor, '30.11 — 250 ₽, с 01.12 — 300 ₽');
        self::assertFalse($byId[self::L2]->withoutCost);
        self::assertSame(0, $byId[self::L1]->cell->fact->costMinor);
        self::assertTrue($byId[self::L1]->withoutCost, 'нет цены — себестоимость 0 и пометка');
        self::assertTrue($byId['none:ozon']->withoutCost, 'продажа без листинга — без себестоимости');
        self::assertTrue($report->withoutCost, 'итог помечен');

        $days = [];
        foreach ($this->report('2026-11-30', '2026-12-06', 'day')->rows as $row) {
            $days[(string) $row->from] = $row->withoutCost;
        }
        self::assertSame(['2026-11-30' => true, '2026-12-01' => true, '2026-12-02' => true, '2026-12-03' => false], \array_slice($days, 0, 4), 'день с продажей без цены или без листинга помечен и в «Динамике»');
        self::assertFalse($this->report('2026-12-01', '2026-12-01', 'day', 'dynamics', ['tags' => [self::TAG]])->withoutCost, 'у L2 цена на 01.12 есть');
    }

    public function testChannelTagAndSearchNarrowPlanAndFact(): void
    {
        $wb = $this->report('2026-11-30', '2026-12-06', 'day', 'dynamics', ['channel' => 'wildberries']);
        self::assertSame([1, 4], [$wb->total->plan->qty, $wb->total->fact->qty]);
        self::assertNull($wb->total->orderedQty);
        self::assertSame(['wildberries' => '2026-11-15'], $wb->factSince);

        $tagged = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['tags' => [self::TAG]]);
        self::assertSame([self::L2], array_map(static fn (SalesPlanFactRow $r): ?string => $r->listingId, $tagged->rows), '«Без листинга» при тегах не показывается');
        self::assertSame([1, 3], [$tagged->total->plan->qty, $tagged->total->fact->qty]);

        $search = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['q' => 'товар 1004']);
        self::assertSame([self::L4], array_map(static fn (SalesPlanFactRow $r): ?string => $r->listingId, $search->rows));
    }

    public function testSkuFilterKeepsAllSizesAndUnmatchedFactOfChosenSkusOnly(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO msp_plan_day (id, company_id, listing_id, channel, plan_date, sales_qty, sales_amount_minor, cost_amount_minor, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [Uuid::uuid7()->toString(), self::COMPANY, self::L3, 'wildberries', '2026-12-03', 2, 1_000_00, 0],
        );

        $wb = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['skus' => ['wildberries:2002']]);
        $byKey = [];
        foreach ($wb->rows as $row) {
            $byKey[$row->listingId ?? 'none:'.$row->channel] = $row->cell->fact->qty;
        }
        ksort($byKey);
        self::assertSame([self::L2 => 3, self::L3 => 0, 'none:wildberries' => 1], $byKey, 'SKU маркетплейса — все его размеры и продажа размера без листинга (XS)');
        self::assertSame([3, 4], [$wb->total->plan->qty, $wb->total->fact->qty]);
        self::assertEquals($wb->total, $this->report('2026-11-30', '2026-12-06', 'day', 'dynamics', ['skus' => ['wildberries:2002']])->total, '«Динамика» — та же выборка');

        $two = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['skus' => ['ozon:1004', 'wildberries:2002']]);
        self::assertSame([3, 5], [$two->total->plan->qty, $two->total->fact->qty], 'продажа SKU 9999 без листинга не выбрана — не попадает');

        $otherChannel = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['skus' => ['ozon:2002']]);
        self::assertSame([], $otherChannel->rows, 'SKU сверяется вместе с маркетплейсом');

        $withChannel = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['skus' => ['ozon:1001', 'wildberries:2002'], 'channel' => 'ozon']);
        self::assertSame([self::L1], array_map(static fn (SalesPlanFactRow $r): ?string => $r->listingId, $withChannel->rows), 'с маркетплейсом — через «И»');

        $withTag = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['skus' => ['wildberries:2002'], 'tags' => [self::TAG]]);
        self::assertSame([self::L2], array_map(static fn (SalesPlanFactRow $r): ?string => $r->listingId, $withTag->rows), 'с тегом «Без листинга» не показывается: тег у строки без листинга неизвестен');

        $foreign = $this->report('2026-11-30', '2026-12-06', 'day', 'listings', ['skus' => ['ozon:1001']]);
        self::assertSame([5, 3], [$foreign->total->plan->qty, $foreign->total->fact->qty], 'план другой компании с тем же SKU не попадает');
    }

    public function testChannelWithoutFactSourceCountsOnlyWhenItHasPlan(): void
    {
        $onlyOzon = [new OrdersCoverage('ozon', '2026-11-01', '2026-12-20', new \DateTimeImmutable('2026-12-20 09:00'))];

        $ozonPlan = $this->report('2026-11-30', '2026-12-06', 'day', 'dynamics', ['q' => '1001'], coverage: $onlyOzon);
        self::assertSame(['ozon' => '2026-11-01', 'wildberries' => null], $ozonPlan->factSince);
        self::assertFalse($ozonPlan->rows[0]->beforeFact, 'плана WB в выборке нет — отсутствие факта WB не делает строки неполными');

        $withWbPlan = $this->report('2026-11-30', '2026-12-06', 'day', coverage: $onlyOzon);
        self::assertTrue($withWbPlan->rows[0]->beforeFact, 'план WB есть, а факта WB нет — строка неполная');
    }

    public function testUntranslatedDaysMarkTheirRowsIncomplete(): void
    {
        $gaps = [new OrdersGap('ozon', '2026-12-02', '2026-12-02'), new OrdersGap('wildberries', '2026-12-10', '2026-12-31')];

        $days = $this->report('2026-11-30', '2026-12-06', 'day', gaps: $gaps);
        self::assertSame([false, false, true, false], array_map(static fn (SalesPlanFactRow $r): bool => $r->beforeFact, \array_slice($days->rows, 0, 4)), 'только день без перевода');
        self::assertSame(1, $days->gapDays);

        $byId = [];
        foreach ($this->report('2026-11-30', '2026-12-06', 'day', 'listings', gaps: $gaps)->rows as $row) {
            $byId[$row->listingId ?? 'none:'.$row->channel] = $row->beforeFact;
        }
        self::assertSame([self::L1 => true, self::L2 => false, self::L4 => true, 'none:ozon' => true, 'none:wildberries' => false], $byId, 'пропуск WB вне периода не касается его строк');
    }

    public function testListingFilterKeepsOnlyThatListingByDay(): void
    {
        $c = self::getContainer();
        $clock = new MockClock('2026-12-20 10:00:00');
        $builder = new SalesPlanFactBuilder($c->get(MarketplaceFacade::class), $c->get(ListingTagFacade::class), new SalesPlanQuery($this->connection), self::orders(), $clock);
        $all = $this->report('2026-11-30', '2026-12-06', 'day');

        $one = $builder->build(self::COMPANY, new SalesPlanFactFilter(new \DateTimeImmutable('2026-11-30'), new \DateTimeImmutable('2026-12-06'), channel: 'ozon', listingId: strtoupper(self::L1)));

        self::assertCount(7, $one->rows, 'все дни периода');
        self::assertSame([1, 0, 2], [$one->rows[0]->cell->fact->qty, $one->rows[1]->cell->fact->qty, $one->rows[2]->cell->fact->qty], 'факт только L1: без L4 и «Без листинга»');
        self::assertLessThan($all->total->fact->qty, $one->total->fact->qty);
        self::assertSame(self::sum($one->rows)->plan->qty, $one->total->plan->qty);
    }

    public function testMaturingDaysAndPlanToDate(): void
    {
        $closed = $this->report('2026-12-01', '2026-12-31', 'day', 'dynamics', [], '2027-01-10');
        self::assertFalse($closed->rows[9]->maturing, '10.12 — 31 день до 10.01');
        self::assertTrue($closed->rows[10]->maturing, '11.12 — 30 дней');
        self::assertSame(21, $closed->maturingDays);

        $current = $this->report('2026-12-01', '2026-12-31', 'day', 'dynamics', [], '2026-12-02');
        self::assertSame([4, 3], [$current->toDate->plan->qty, $current->toDate->fact->qty], 'к дате — по вчера (01.12) включительно');
        self::assertSame(2, $current->maturingDays, 'будущие дни не дозревают');
    }

    /**
     * @param list<SalesPlanFactRow> $rows
     */
    private static function sum(array $rows): PlanFactCell
    {
        return array_reduce($rows, static fn (PlanFactCell $sum, SalesPlanFactRow $row): PlanFactCell => $sum->merge($row->cell), new PlanFactCell());
    }

    /**
     * @param array<string, mixed> $query
     * @param list<OrdersCoverage>|null $coverage
     * @param list<OrdersGap> $gaps
     */
    private function report(string $from, string $to, string $step, string $view = 'dynamics', array $query = [], string $today = '2026-12-20', ?array $coverage = null, array $gaps = []): SalesPlanFactReport
    {
        $c = self::getContainer();
        $clock = new MockClock($today.' 10:00:00');
        $builder = new SalesPlanFactBuilder($c->get(MarketplaceFacade::class), $c->get(ListingTagFacade::class), new SalesPlanQuery($this->connection), self::orders($coverage, $gaps), $clock);

        return $builder->build(self::COMPANY, SalesPlanFactFilter::fromQuery(['from' => $from, 'to' => $to, 'step' => $step, 'view' => $view] + $query, $clock->now()));
    }

    private function seed(): void
    {
        $owner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000005101')->withEmail('sales-plan-fact@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY)->withOwner($owner)->build();
        $otherOwner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000005102')->withEmail('sales-plan-fact-2@example.test')->build();
        $other = CompanyBuilder::aCompany()->withId(self::OTHER)->withOwner($otherOwner)->build();
        foreach ([$owner, $company, $otherOwner, $other] as $entity) {
            $this->em->persist($entity);
        }
        foreach ([
            self::L1 => [$company, MarketplaceType::OZON, '1001', null],
            self::L2 => [$company, MarketplaceType::WILDBERRIES, '2002', 'M'],
            self::L3 => [$company, MarketplaceType::WILDBERRIES, '2002', 'L'],
            self::L4 => [$company, MarketplaceType::OZON, '1004', null],
            self::FOREIGN => [$other, MarketplaceType::OZON, '1001', null],
        ] as $id => [$owning, $marketplace, $sku, $size]) {
            $listing = MarketplaceListingBuilder::aListing()->withId($id)->forCompany($owning)->withMarketplace($marketplace)->withMarketplaceSku($sku)->withName('Товар '.$sku)->build();
            $listing->setSize($size);
            $this->em->persist($listing);
        }
        $this->em->persist(MarketplaceListingTagBuilder::aTag()->withId(self::TAG)->forCompanyId(self::COMPANY)->withName('хит')->build());
        $this->em->flush();
        $this->connection->executeStatement('INSERT INTO marketplace_listing_tag_assignments (listing_id, tag_id, company_id, created_at) VALUES (?, ?, ?, NOW())', [self::L2, self::TAG, self::COMPANY]);
        foreach ([['2026-01-01', '2026-11-30', '250.00'], ['2026-12-01', null, '300.00']] as [$fromDate, $toDate, $price]) {
            $this->connection->insert('marketplace_inventory_cost_prices', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY, 'listing_id' => self::L2, 'effective_from' => $fromDate,
                'effective_to' => $toDate, 'price_amount' => $price, 'price_currency' => 'RUB', 'created_at' => '2026-11-30 10:00:00',
            ]);
        }
        foreach ([
            [self::COMPANY, self::L1, 'ozon', '2026-11-30', 2, 2_000_00, 800_00],
            [self::COMPANY, self::L1, 'ozon', '2026-12-01', 3, 3_000_00, 1_200_00],
            [self::COMPANY, self::L2, 'wildberries', '2026-12-01', 1, 500_00, 250_00],
            [self::OTHER, self::FOREIGN, 'ozon', '2026-12-01', 99, 99_00, 0],
        ] as $cell) {
            $this->connection->executeStatement(
                'INSERT INTO msp_plan_day (id, company_id, listing_id, channel, plan_date, sales_qty, sales_amount_minor, cost_amount_minor, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
                [Uuid::uuid7()->toString(), ...$cell],
            );
        }
        $this->em->clear();
    }

    /**
     * Когорты Stage 4 без перевода фактов: фильтр периода и канала — как у настоящего Facade.
     *
     * @param list<OrdersCoverage>|null $coverage
     * @param list<OrdersGap> $gaps
     */
    private static function orders(?array $coverage = null, array $gaps = []): MarketplaceOrdersFacadeInterface
    {
        return new class($coverage, $gaps) implements MarketplaceOrdersFacadeInterface {
            /**
             * @param list<OrdersCoverage>|null $coverage
             * @param list<OrdersGap> $gaps
             */
            public function __construct(private readonly ?array $coverage, private readonly array $gaps)
            {
            }

            public function gaps(string $companyId): array
            {
                return $this->gaps;
            }

            public function cohortRows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?string $channel = null): array
            {
                $rows = [
                    new OrderCohortRow('ozon', '2026-11-30', '1001', '', 1, 1_000_00, 3, 3_000_00, 1, 1),
                    new OrderCohortRow('ozon', '2026-12-02', '1001', '', 2, 1_900_00, 2, 1_900_00, 0, 0),
                    new OrderCohortRow('ozon', '2026-12-02', '1004', '', 1, 50_00, 1, 50_00, 0, 0),
                    new OrderCohortRow('ozon', '2026-12-02', '9999', '', 1, 70_00, 1, 70_00, 0, 0),
                    new OrderCohortRow('wildberries', '2026-11-30', '2002', 'М', 1, 600_00, null, null, null, null),
                    new OrderCohortRow('wildberries', '2026-12-01', '2002', 'M', 2, 1_200_00, null, null, null, null),
                    new OrderCohortRow('wildberries', '2026-12-01', '2002', 'XS', 1, 500_00, null, null, null, null),
                ];

                return array_values(array_filter($rows, static fn (OrderCohortRow $r): bool => $r->orderDate >= $from->format('Y-m-d') && $r->orderDate <= $to->format('Y-m-d') && (null === $channel || $r->channel === $channel)));
            }

            public function coverage(string $companyId): array
            {
                return $this->coverage ?? [
                    new OrdersCoverage('ozon', '2026-11-01', '2026-12-20', new \DateTimeImmutable('2026-12-20 09:00')),
                    new OrdersCoverage('wildberries', '2026-11-15', '2026-12-20', new \DateTimeImmutable('2026-12-20 09:00')),
                ];
            }
        };
    }
}
