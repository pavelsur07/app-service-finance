<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceEconomics;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Enum\TaxRegime;
use App\Company\Enum\VatMode;
use App\Marketplace\Entity\Inventory\MarketplaceInventoryCostPrice;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyTaxProfileBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Inventory\StockSnapshotBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingTagBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

final class SkuEconomicsPageTest extends WebTestCaseBase
{
    private const URL = '/marketplace/economics';
    private const API_URL = '/api/marketplace-economics/sku';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000991';

    public function testStockOnlyRowsFollowFiltersAndDoNotChangeProfit(): void
    {
        $client = static::createClient();
        [$owner, $listingId] = $this->seed();
        $date = new \DateTimeImmutable('2026-11-10');
        $this->day('2026-11-10');
        $this->line('2026-11-10', $listingId, 'sale', 'revenue', 10000, 1);
        $company = $this->em()->getReference(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $listing = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace(MarketplaceType::OZON)
            ->withMarketplaceSku('STOCK')->withSupplierSku('ART-21')->build();
        $this->em()->persist($listing);
        $this->em()->persist(StockSnapshotBuilder::aStockSnapshot()->withCompanyId(self::COMPANY_ID)
            ->withSnapshotDate($date)->withSnapshotAt($date->setTime(8, 0))->withSource(MarketplaceType::OZON)
            ->withListingId($listing->getId())->withProductId(null)->withFulfillmentType('fbo')->withQuantity('3.250')->build());
        $this->em()->persist(new MarketplaceInventoryCostPrice(Uuid::uuid7()->toString(), self::COMPANY_ID, $listing, $date, '10.50'));
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        $period = ['from' => '2026-11-10', 'to' => '2026-11-10'];
        $report = $this->api($client, $period);
        self::assertSame(2, $report['total_rows']);
        self::assertSame('100.00', $report['total']['full']);
        self::assertNull($report['rows'][0]['metrics']['stock_qty']);
        self::assertSame('34.13', $report['total']['stock_value']);
        $found = $this->api($client, $period + ['q' => 'ART-21', 'connection' => 'cabinet-1']);
        self::assertSame('STOCK', $found['rows'][0]['sku']);
        self::assertSame(3.25, $found['total']['stock_qty']);
        self::assertSame(0, $this->api($client, $period + ['channel' => 'wildberries'])['total_rows']);
        self::assertSame(0, $this->api($client, $period + ['connection' => 'other'])['total_rows']);
        $this->day('2026-11-10', 'cabinet-2');
        $single = $this->api($client, $period + ['connection' => 'cabinet-1']);
        self::assertSame(1, $single['total_rows']);
        self::assertNull($single['total']['stock_qty']);
        self::assertNotEmpty($single['stock_notes']);
    }

    public function testPreviousPeriodIncludesMatchingListingsWithoutCurrentActivity(): void
    {
        $client = static::createClient();
        [$owner, $id] = $this->seed();
        $this->day('2026-11-10');
        $this->line('2026-11-09', $id, 'sale', 'revenue', 12345, 1);
        $this->line('2026-11-09', null, 'fine', 'overhead', -500);
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-10'];
        $found = $this->api($client, $period + ['q' => 'SKU-991']);
        self::assertSame(0, $found['total_rows']);
        self::assertSame('-123.45', $found['kpi_change']['full']);
        self::assertSame('123.45', $found['previous_total']['full']);
        self::assertSame('0.00', $this->api($client, $period + ['q' => 'other'])['previous_total']['full']);
        self::assertNull($this->api($client, $period + ['q' => 'other'])['kpi_change']);
        self::assertSame('118.45', $this->api($client, $period)['previous_total']['full']);
    }

    public function testCostBreakdownAndPerUnitMeasuresAcrossPeriods(): void
    {
        $client = static::createClient();
        [$owner, $id] = $this->seed();
        $this->day('2026-11-10');
        $this->line('2026-11-10', $id, 'sale', 'revenue', 100000, 3);
        $this->line('2026-11-10', $id, 'return', 'revenue', -20000, 1);
        $this->line('2026-11-10', $id, 'cost_price', 'cost_price', -40000, 2);
        $this->line('2026-11-10', $id, 'commission', 'md1', -8000);
        $this->line('2026-11-10', $id, 'ads_allocated', 'md2', -3000, null, 'legacy_clicks_share');
        $this->line('2026-11-10', null, 'ads_allocated', 'md2', 3000, null, 'legacy_clicks_share');
        $this->line('2026-11-10', null, 'ads_cpc', 'md2', -3000);
        $this->line('2026-11-10', $id, 'promo_premium', 'md2', -2000);
        $this->line('2026-11-10', $id, 'promo_reviews', 'md2', -1000);
        $this->line('2026-11-10', $id, 'fine', 'overhead', -4000);
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        $period = ['from' => '2026-11-10', 'to' => '2026-11-18'];
        $report = $this->api($client, $period);
        self::assertSame(['2026-11-01', '2026-11-09'], [$report['previous_from'], $report['previous_to']]);
        self::assertNull($report['kpi_change'], 'без операций прошлого периода изменение неизвестно');
        $m = $report['total'];
        self::assertSame(['-200.00', '40.00', '-180.00'], [$m['returns_amount'], $m['commission_per_unit'], $m['total_costs']]);
        self::assertSame(['160.00', '130.00', '110.00', 55], [$m['md1_per_unit'], $m['md2_per_unit'], $m['full_per_unit'], $m['roi']]);
        self::assertSame(['-30.00', '-20.00', '-10.00'], [$m['advertising'], $m['subscriptions'], $m['other_promotion']]);
        self::assertCount(5, $m['cost_details']);
        self::assertSame($report['rows'][0]['metrics']['cost_details'], $m['cost_details']);
        self::assertSame([], $report['unallocated']['cost_details']);
        self::assertSame('-30.00', $this->api($client, $period + ['alloc' => '0'])['unallocated']['advertising']);
        self::assertSame($m['total_costs'], $this->api($client, $period + ['group' => 'category'])['groups'][0]['metrics']['total_costs']);
    }

    public function testSelfBuyoutsAreSeparatedByDefaultAndShownAsMarketplaceReportOnRequest(): void
    {
        $client = static::createClient();
        [$owner, $id] = $this->seed();
        $this->day('2026-11-10');
        $this->line('2026-11-10', $id, 'sale', 'revenue', 300000, 3);
        $this->line('2026-11-10', $id, 'commission', 'md1', -60000);
        $this->line('2026-11-10', $id, 'cost_price', 'cost_price', -90000, 3);
        // самовыкуп 1 из 3 — строки витрины с ключом self_buyout
        $this->line('2026-11-10', $id, 'sale', 'revenue', -100000, -1, 'self_buyout');
        $this->line('2026-11-10', $id, 'commission', 'md1', 20000, null, 'self_buyout');
        $this->line('2026-11-10', $id, 'self_buyout', 'md2', 80000, null, 'self_buyout');
        $this->line('2026-11-10', $id, 'self_buyout', 'external', -100000, 1, 'self_buyout');
        $this->line('2026-11-10', $id, 'cost_price', 'cost_price', 30000, -1, 'self_buyout');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-10'];

        $m = $this->api($client, $period)['total'];
        self::assertSame([2, '2000.00', 1, '0.00', '0.00', 33.3], [$m['sales_qty'], $m['revenue'], $m['self_buyout_qty'], $m['self_buyout'], $m['self_buyout_per_unit'], $m['self_buyout_share']]);
        self::assertSame(['-600.00', '0.00', '800.00'], [$m['commission'], $m['ads'], $m['md2']]);

        $mp = $this->api($client, $period + ['self_buyouts' => '0'])['total'];
        self::assertSame([3, '3000.00', 0, '0.00', null, '1500.00'], [$mp['sales_qty'], $mp['revenue'], $mp['self_buyout_qty'], $mp['self_buyout'], $mp['self_buyout_per_unit'], $mp['md2']]);
        // без разнесения перенос самовыкупа остаётся
        self::assertSame(1, $this->api($client, $period + ['alloc' => '0'])['total']['self_buyout_qty']);
        self::assertSame(1, $this->api($client, $period + ['sort' => 'selfBuyoutShare'])['total_rows']);
        $this->api($client, $period + ['self_buyouts' => '2'], 422);

        // «Динамика»: самовыкупы отдельной колонкой внутри продвижения; итог СМ2 — как у R1 в том же виде
        $crawler = $client->request('GET', '/marketplace/economics/dynamics', $period + ['step' => 'day']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('th:contains("Самовыкупы, ₽")');
        self::assertMatchesRegularExpression('/−600,00 800,00 0,00 0,00 0,00/u', $crawler->filter('tr.me-totals')->text());
        $crawler = $client->request('GET', '/marketplace/economics/dynamics', $period + ['step' => 'day', 'self_buyouts' => '0']);
        self::assertSelectorNotExists('th:contains("Самовыкупы, ₽")');
        self::assertMatchesRegularExpression('/^Итого 3 3\s000,00 .* 1\s500,00 1\s500,00 50,0 %$/u', $crawler->filter('tr.me-totals')->text(), 'самовыкуп — обычная продажа, СМ2 как у R1');
    }

    public function testShowsSkuLevelsUnallocatedAndCabinetTotal(): void
    {
        $client = static::createClient();
        [$owner, $listingId] = $this->seed();
        $this->line('2026-11-10', $listingId, 'sale', 'revenue', 300000, 3);
        $this->line('2026-11-10', $listingId, 'cost_price', 'cost_price', -90000, 3);
        $this->line('2026-11-10', $listingId, 'commission', 'md1', -45000);
        $this->line('2026-11-10', $listingId, 'ads_allocated', 'md2', -15000);
        $this->line('2026-11-10', $listingId, 'overhead_share', 'overhead', -5000);
        $this->line('2026-11-10', null, 'subscription', 'overhead', -8000);
        $this->line('2026-11-10', null, 'overhead_share', 'overhead', 5000);
        // прошлый период (01.11–09.11 для 10.11–18.11): СМ2 SKU = 1 000 ₽
        $this->line('2026-11-05', $listingId, 'sale', 'revenue', 100000, 1);
        $this->day('2026-11-10');

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        // СМ1 = 3000 − 900 − 450 = 1650; СМ2 = 1500; СМ3 = 1450; итог кабинета: 1450 − 30 нераспределённой подписки
        $json = $this->api($client, ['from' => '2026-11-10', 'to' => '2026-11-18']);
        self::assertTrue($json['has_data']);
        self::assertSame([['cabinet-1'], ['ozon'], null, null], [$json['connections'], $json['channels'], $json['group_by'], $json['groups']]);
        self::assertSame(['2026-11-10', '2026-11-18', 1], [$json['from'], $json['to'], $json['days']]);
        self::assertSame([1, 1, 50], [$json['total_rows'], $json['page'], $json['limit']]);
        self::assertCount(1, $json['rows']);
        $apiRow = $json['rows'][0];
        self::assertSame(['SKU-991', 'Платье', 'ozon', null, [], 'A', 'A'], [$apiRow['sku'], $apiRow['title'], $apiRow['channel'], $apiRow['category'], $apiRow['tags'], $apiRow['abc_revenue'], $apiRow['abc_profit']]);
        self::assertSame([3, 0, '3000.00', '-900.00', '2100.00', '-450.00', '1650.00', '-150.00', '1500.00', '-50.00', '1450.00'], array_map(
            static fn (string $key): int|string => $apiRow['metrics'][$key],
            ['sales_qty', 'returns_qty', 'revenue', 'cost_price', 'gross', 'commission', 'md1', 'ads', 'md2', 'overhead', 'full'],
        ));
        self::assertEquals([55.0, 5.0, 50.0, 48.3], [$apiRow['metrics']['md1_pct'], $apiRow['metrics']['drr'], $apiRow['metrics']['md2_pct'], $apiRow['metrics']['full_pct']]);
        self::assertSame(['300.00', '0.00', '50.00', '1000.00'], [$apiRow['metrics']['cost_price_per_unit'], $apiRow['metrics']['logistics_per_unit'], $apiRow['metrics']['cac_per_unit'], $apiRow['metrics']['average_check']]);
        self::assertSame(['500.00', '420.00', '-680.00'], [$json['kpi_change']['md2'], $json['kpi_change']['full'], $json['kpi_change']['total_costs']]);
        self::assertSame(['-30.00', '1420.00'], [$json['unallocated']['full'], $json['total']['full']]);
        self::assertNull($json['unallocated']['average_check'], 'нет проданных единиц — значения на единицу нет');
        self::assertNull($this->api($client, ['from' => '2026-11-10', 'to' => '2026-11-18', 'alloc' => '0'])['rows'][0]['abc_profit'], 'без разнесения класса по СМ3 нет');

        $client->request('GET', self::API_URL.'/export', ['from' => '2026-11-10', 'to' => '2026-11-18']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $client->getResponse()->headers->get('Content-Type'));

        // прежняя ссылка на файл со страницы (и старый скаляр категории) ведёт на тот же экспорт
        $client->request('GET', self::URL, ['from' => '2026-11-10', 'to' => '2026-11-18', 'format' => 'xlsx', 'category' => 'none', 'page' => '2']);
        self::assertResponseRedirects(self::API_URL.'/export?'.http_build_query(['from' => '2026-11-10', 'to' => '2026-11-18', 'category' => ['none']]));
        $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $client->getResponse()->headers->get('Content-Type'));
    }

    public function testVatFromRevenueWithSppByTaxProfileOfEachMonth(): void
    {
        $client = static::createClient();
        [$owner, $listingId] = $this->seed();
        $em = $this->em();
        $em->persist(CompanyTaxProfileBuilder::aProfile()->forCompany(self::COMPANY_ID)->with(TaxRegime::USN, VatMode::EXEMPT)->validFrom(null)->build());
        $em->persist(CompanyTaxProfileBuilder::aProfile()->withId('01930000-0000-7000-8000-00000000a002')->forCompany(self::COMPANY_ID)->with(TaxRegime::USN, VatMode::USN_5)->validFrom('2026-11-01')->build());
        $em->flush();
        // октябрь без НДС, ноябрь — 5 % с выручки с СПП: (2 400 − 300) × 5 / 105 = 100
        $this->line('2026-10-31', $listingId, 'sale', 'revenue', 100000, 1);
        $this->line('2026-11-01', $listingId, 'sale', 'revenue', 240000, 2);
        $this->line('2026-11-01', $listingId, 'spp', 'info', 30000);
        $this->line('2026-11-01', $listingId, 'ads_settlement', 'info', -50000);
        $this->day('2026-10-31');
        $this->day('2026-11-01');

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        // удержание за рекламу — не СПП; СМ1 = 3 300 без себестоимости и затрат, СМ1 % = 3 300 / 3 400
        $metrics = $this->api($client, ['from' => '2026-10-31', 'to' => '2026-11-01'])['rows'][0]['metrics'];
        self::assertSame(['3100.00', '-100.00', '3300.00', '300.00', 97.1], [$metrics['revenue_with_spp'], $metrics['vat'], $metrics['revenue_net'], $metrics['spp'], $metrics['md1_pct']]);
    }

    public function testWithoutAllocationCostsWithoutSkuStayInUnallocatedRow(): void
    {
        $client = static::createClient();
        [$owner, $listingId] = $this->seed();
        $this->line('2026-11-10', $listingId, 'sale', 'revenue', 300000, 3);
        // drop-off без SKU 10 ₽ и его разнесение парой строк (доля на SKU + обратная без SKU)
        $this->line('2026-11-10', null, 'logistics_to_dropoff', 'md1', -1000);
        $this->line('2026-11-10', $listingId, 'logistics_to_dropoff', 'md1', -1000, null, 'sales_qty_share');
        $this->line('2026-11-10', null, 'logistics_to_dropoff', 'md1', 1000, null, 'sales_qty_share');
        $this->line('2026-11-10', null, 'subscription', 'overhead', -800);
        $this->line('2026-11-10', $listingId, 'overhead_share', 'overhead', -800, null, 'revenue_share');
        $this->line('2026-11-10', null, 'overhead_share', 'overhead', 800, null, 'revenue_share');
        $this->day('2026-11-10');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-10'];

        // с разнесением drop-off — у SKU; без него у SKU только свои затраты, затрата без SKU — в «Нераспределено»,
        // итог кабинета тот же; СМ2 «Нераспределено» = −10 drop-off
        $json = $this->api($client, $period);
        self::assertSame(['-10.00', '0.00', '-10.00'], [$json['rows'][0]['metrics']['logistics_to'], $json['unallocated']['logistics_to'], $json['total']['logistics_to']]);
        $json = $this->api($client, $period + ['alloc' => '0']);
        self::assertSame(['0.00', '-10.00', '-10.00', '-10.00'], [$json['rows'][0]['metrics']['logistics_to'], $json['unallocated']['logistics_to'], $json['total']['logistics_to'], $json['unallocated']['md2']]);
    }

    public function testRejectsInvalidParametersAndReportsNoDataWithoutShowcase(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        $error = $this->api($client, ['from' => '2025-01-01', 'to' => '2026-01-02'], 422)['error'];
        self::assertSame('invalid_report_filter', $error['code']);
        self::assertStringContainsString('не больше 366 дней', $error['message']);
        self::assertSame('invalid_report_filter', $this->api($client, ['channel' => 'amazon'], 422)['error']['code']);
        $error = $this->api($client, ['from' => '10.11.2026', 'limit' => '201', 'sort' => 'unknown', 'tags' => ['not-a-uuid'], 'tags_mode' => 'some'], 422)['error'];
        self::assertSame('validation_failed', $error['code']);
        self::assertEqualsCanonicalizing(['from', 'limit', 'sort', 'tags[0]', 'tagsMode'], array_keys($error['fields']));
        // старая ссылка со скаляром `category=` — забота острова и страницы: API принимает только список
        self::assertSame('validation_failed', $this->api($client, ['category' => 'none'], 422)['error']['code']);

        $json = $this->api($client, ['from' => '2026-11-01', 'to' => '2026-11-10']);
        self::assertFalse($json['has_data']);
        self::assertSame([[], 0], [$json['rows'], $json['total_rows']]);
        // период по умолчанию — последние 30 дней по вчера
        $today = new \DateTimeImmutable('today');
        $json = $this->api($client, []);
        self::assertSame([$today->modify('-30 days')->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d')], [$json['from'], $json['to']]);
    }

    public function testApiRequiresLogin(): void
    {
        $client = static::createClient();
        foreach ([self::API_URL, self::API_URL.'/export'] as $url) {
            $client->request('GET', $url);

            self::assertResponseRedirects('/login', 302, $url);
        }
    }

    public function testPageIsIslandShellAndApiTakesPageParameters(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $tag = MarketplaceListingTagBuilder::aTag()->forCompanyId(self::COMPANY_ID)->build();
        $this->em()->persist($tag);
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $this->day('2026-11-10');
        $this->day('2026-11-11', 'cabinet-2');
        $params = ['connection' => 'cabinet-2', 'from' => '2026-11-10', 'to' => '2026-11-18', 'q' => 'SKU-991', 'tags' => [$tag->getId()], 'alloc' => '0', 'sort' => 'revenue', 'dir' => 'asc', 'limit' => '1'];

        // страница — только shell: адрес разбирает остров, поэтому она открывается и с неверными параметрами
        $crawler = $client->request('GET', self::URL, ['from' => 'не дата', 'sort' => 'unknown', 'page' => '99'] + $params);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[data-ui-mode="legacy"]');
        self::assertCount(1, $crawler->filter('[data-island="marketplace-economics-sku"][data-props]'));
        self::assertSelectorNotExists('table');

        // API читает те же имена параметров, что адрес страницы
        $json = $this->api($client, $params);
        self::assertSame([[], 0, '0.00'], [$json['rows'], $json['total_rows'], $json['total']['revenue']]);
        self::assertSame(['cabinet-1', 'cabinet-2'], $json['connections']);
        // кабинеты без подключения у компании — подписью без данных, id — только ключом
        self::assertSame([
            'cabinet-1' => ['label' => 'Нет подключения · net1', 'marketplace' => null, 'named' => false],
            'cabinet-2' => ['label' => 'Нет подключения · net2', 'marketplace' => null, 'named' => false],
        ], $json['connection_labels']);
        // выбранный кабинет без витрины за период — тоже с подписью
        $other = $this->api($client, ['connection' => 'cabinet-9', 'from' => '2026-11-10', 'to' => '2026-11-18']);
        self::assertSame('Нет подключения · net9', $other['connection_labels']['cabinet-9']['label']);
        self::assertSame(['2026-11-10', '2026-11-18', 1], [$json['from'], $json['to'], $json['limit']]);
    }

    public function testSectionTabsShareHeadAndHighlightOwnMenuItem(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        foreach (['', '/dynamics', '/pl', '/quality'] as $tab) {
            $client->request('GET', self::URL.$tab);
            self::assertResponseIsSuccessful($tab);
            self::assertSelectorCount(1, 'aside .dropdown-item.active', $tab);
            self::assertSelectorTextSame('aside .dropdown-item.active', 'Экономика SKU (новая)', $tab);
            if ('' === $tab) {
                continue; // шапку «По SKU (NEW)» рисует остров — SkuEconomicsView.tsx
            }
            self::assertSelectorTextSame('.vf-page-head .breadcrumb-item.active[aria-current="page"]', 'Экономика SKU', $tab);
            self::assertSelectorTextSame('.vf-page-head h1', 'Экономика SKU', $tab);
            self::assertSelectorTextContains('.vf-page-head__lead', 'Прибыль по каждому товару', $tab);
            self::assertSectionTabs($client->getCrawler(), ['/dynamics' => 'Динамика', '/pl' => 'ОПиУ', '/quality' => 'Качество данных'][$tab]);
        }

        // прежний отчёт — вкладка раздела: из него можно вернуться
        $crawler = $client->request('GET', '/marketplace-analytics/unit-extended');
        self::assertResponseIsSuccessful();
        self::assertSectionTabs($crawler, 'По SKU');
        self::assertSelectorExists('#react-unit-extended');
        // своего пункта меню у отчёта нет: подсвечен раздел, в котором он вкладка
        self::assertSelectorTextSame('aside .dropdown-item.active', 'Экономика SKU (новая)');
        self::assertSelectorNotExists('aside .dropdown-item[href="/marketplace-analytics/unit-extended"]');
        foreach (['/marketplace-analytics/snapshots', '/marketplace-analytics/cost-mappings'] as $page) {
            $client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertSelectorCount(1, 'aside .dropdown-item.active', $page);
            self::assertSelectorTextSame('aside .dropdown-item.active', 'Экономика SKU (новая)', $page);
        }

        $client->request('GET', '/marketplace');
        self::assertSelectorCount(1, 'aside .dropdown-item.active');
        self::assertSelectorTextSame('aside .dropdown-item.active', 'Начисления');
    }

    private static function assertSectionTabs(Crawler $crawler, string $active): void
    {
        $tabs = $crawler->filter('nav[aria-label="Отчёт"] a.nav-link');
        self::assertSame(
            ['По SKU (NEW)', 'По SKU', 'Динамика', 'ОПиУ', 'Качество данных', 'Самовыкупы'],
            $tabs->each(static fn (Crawler $a): string => trim($a->text())),
        );
        self::assertSame(['/marketplace/economics', '/marketplace-analytics/unit-extended'], [$tabs->eq(0)->attr('href'), $tabs->eq(1)->attr('href')]);
        self::assertSame([$active], $crawler->filter('nav[aria-label="Отчёт"] a.active[aria-current="page"]')->each(static fn (Crawler $a): string => trim($a->text())));
    }

    public function testSortingPaginationAndCompanyIsolation(): void
    {
        $client = static::createClient();
        [$owner, $listingId] = $this->seed();
        $this->line('2026-11-10', $listingId, 'sale', 'revenue', 100000, 1);
        $this->day('2026-11-10');
        $company = $this->em()->getReference(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $sellerArticle = str_repeat('Артикул продавца ', 6).'2';
        $second = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplaceSku('SKU-SECOND')->withName('')->withSupplierSku($sellerArticle)->build();
        $this->em()->persist($second);
        $this->em()->flush();
        $this->line('2026-11-10', (string) $second->getId(), 'sale', 'revenue', 200000, 2);
        $db = static::getContainer()->get(Connection::class);
        $db->insert('me_day_line', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => Uuid::uuid7()->toString(), 'channel' => 'ozon', 'connection_ref' => 'foreign-cabinet',
            'operation_date' => '2026-11-10', 'listing_id' => Uuid::uuid7()->toString(), 'measure' => 'sale', 'level' => 'revenue', 'amount_minor' => 99999999, 'quantity' => 999,
        ]);
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $params = ['from' => '2026-11-10', 'to' => '2026-11-18', 'sort' => 'revenue', 'dir' => 'asc', 'limit' => '1', 'page' => '2'];
        // вторая страница по возрастанию выручки — SKU без названия: остров покажет артикул продавца
        $json = $this->api($client, $params);
        self::assertSame(['SKU-SECOND', '', $sellerArticle], [$json['rows'][0]['sku'], $json['rows'][0]['title'], $json['rows'][0]['supplier_sku']]);
        self::assertSame([2, 2, 1, '3000.00'], [$json['total_rows'], $json['page'], $json['limit'], $json['total']['revenue']]);
        self::assertCount(1, $json['rows']);
        self::assertSame(['cabinet-1'], $json['connections']);
        self::assertStringNotContainsString('foreign-cabinet', (string) $client->getResponse()->getContent());
        self::assertSame('SKU-SECOND', $this->api($client, ['dir' => 'desc', 'page' => '1'] + $params)['rows'][0]['sku']);
        self::assertSame('page_out_of_range', $this->api($client, ['page' => '3'] + $params, 422)['error']['code']);
    }

    public function testSortsByAnyColumnCostsByExpenseAndEmptyValuesLast(): void
    {
        $client = static::createClient();
        [$owner, $dress] = $this->seed();
        $company = $this->em()->getReference(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $trousers = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplaceSku('SKU-B')->withName('Брюки')->build();
        $belt = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplaceSku('SKU-C')->withName('аксессуар')->build();
        $this->em()->persist($trousers);
        $this->em()->persist($belt);
        $this->em()->flush();
        // «Платье»: 1 шт., чек 1 000, комиссия 300 (СМ1 70 %); «Брюки»: 4 шт., чек 500, комиссия 100 (95 %);
        // «аксессуар»: без продаж, только комиссия 50 — процентов и значений на единицу нет.
        $this->line('2026-11-10', $dress, 'sale', 'revenue', 100000, 1);
        $this->line('2026-11-10', $dress, 'commission', 'md1', -30000);
        $this->line('2026-11-10', (string) $trousers->getId(), 'sale', 'revenue', 200000, 4);
        $this->line('2026-11-10', (string) $trousers->getId(), 'commission', 'md1', -10000);
        $this->line('2026-11-10', (string) $belt->getId(), 'commission', 'md1', -5000);
        $this->day('2026-11-10');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $order = fn (string $sort, string $dir): array => array_column($this->api($client, ['from' => '2026-11-10', 'to' => '2026-11-10', 'sort' => $sort, 'dir' => $dir])['rows'], 'sku');

        // затраты хранятся со знаком «−»: «по убыванию» — самый большой расход сверху, как у «Рекламы»
        self::assertSame(['SKU-991', 'SKU-B', 'SKU-C'], $order('commission', 'desc'));
        self::assertSame(['SKU-C', 'SKU-B', 'SKU-991'], $order('commission', 'asc'));
        self::assertSame(['SKU-991', 'SKU-B', 'SKU-C'], $order('totalCosts', 'desc'));
        self::assertSame(['SKU-B', 'SKU-991', 'SKU-C'], $order('fullPerUnit', 'asc'));
        // нет значения — в конце при любом направлении
        self::assertSame(['SKU-991', 'SKU-B', 'SKU-C'], $order('averageCheck', 'desc'));
        self::assertSame(['SKU-B', 'SKU-991', 'SKU-C'], $order('averageCheck', 'asc'));
        self::assertSame(['SKU-B', 'SKU-991', 'SKU-C'], $order('md1Pct', 'desc'));
        self::assertSame(['SKU-991', 'SKU-B', 'SKU-C'], $order('md1Pct', 'asc'));
        // текст — без учёта регистра
        self::assertSame(['SKU-C', 'SKU-B', 'SKU-991'], $order('title', 'asc'));
        self::assertSame(['SKU-991', 'SKU-B', 'SKU-C'], $order('title', 'desc'));
        self::assertSame(['SKU-991', 'SKU-B', 'SKU-C'], $order('sku', 'asc'));
        // ABC: «по убыванию» — лучший класс сверху
        $classes = array_column($this->api($client, ['from' => '2026-11-10', 'to' => '2026-11-10', 'sort' => 'abcRevenue', 'dir' => 'desc'])['rows'], 'abc_revenue');
        $sorted = $classes;
        sort($sorted);
        self::assertSame($sorted, $classes);
        self::assertSame('A', $classes[0]);
        // прежние значения сортировки работают как раньше
        self::assertSame(['SKU-B', 'SKU-991', 'SKU-C'], $order('md2', 'desc'));
        self::assertSame(['SKU-B', 'SKU-991', 'SKU-C'], $order('sales', 'desc'));
    }

    /**
     * Регресс: `<=>` сравнивал числовые строки как числа, остальные — побайтно. На смеси («451» < «1984» как
     * числа, «1984» < «20 лет…» и «20 лет…» < «451» как строки) порядок зависел от порядка строк из БД.
     */
    public function testTextSortIsNaturalOrderForNumericLookingValues(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $company = $this->em()->getReference(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        // «0» — название, а не его отсутствие: артикул продавца «яяя» в сортировку не идёт
        foreach ([['999', '451'], ['1e3', '1984'], ['x-7', '20 лет спустя'], ['z-0', '0']] as [$sku, $name]) {
            $listing = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplaceSku($sku)->withName($name)->withSupplierSku('яяя')->build();
            $this->em()->persist($listing);
            $this->em()->flush();
            $this->line('2026-11-10', (string) $listing->getId(), 'sale', 'revenue', 100000, 1);
        }
        $this->day('2026-11-10');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $order = fn (string $sort, string $dir, string $field): array => array_column($this->api($client, ['from' => '2026-11-10', 'to' => '2026-11-10', 'sort' => $sort, 'dir' => $dir])['rows'], $field);

        // «1e3» — текст, а не тысяча
        self::assertSame(['1e3', '999', 'x-7', 'z-0'], $order('sku', 'asc', 'sku'));
        self::assertSame(['z-0', 'x-7', '999', '1e3'], $order('sku', 'desc', 'sku'));
        self::assertSame(['0', '20 лет спустя', '451', '1984'], $order('title', 'asc', 'title'));
        self::assertSame(['1984', '451', '20 лет спустя', '0'], $order('title', 'desc', 'title'));
    }

    /**
     * Страница открыта для одной компании, а в другой вкладке активной стала другая: остров шлёт компанию
     * страницы, и отчёт другой компании под прежней шапкой не отдаётся — ни таблицей, ни файлом.
     */
    public function testApiRefusesReportWhenPageCompanyIsNoLongerActive(): void
    {
        $client = static::createClient();
        [$owner, $dress] = $this->seed();
        $this->line('2026-11-10', $dress, 'sale', 'revenue', 100000, 1);
        $this->day('2026-11-10');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-10'];

        self::assertCount(1, $this->api($client, $period + ['company' => self::COMPANY_ID])['rows']);
        $client->request('GET', self::API_URL.'/export', $period + ['company' => self::COMPANY_ID]);
        self::assertResponseIsSuccessful();
        foreach ([self::API_URL, self::API_URL.'/export'] as $url) {
            $client->request('GET', $url, $period + ['company' => '11111111-1111-1111-1111-00000000ffff']);
            self::assertResponseStatusCodeSame(409, $url);
            $error = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['error'];
            self::assertSame('company_changed', $error['code']);
            self::assertNotSame('', $error['message']);
        }
        self::assertSame('validation_failed', $this->api($client, $period + ['company' => 'not-a-uuid'], 422)['error']['code']);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function api(KernelBrowser $client, array $query, int $status = 200): array
    {
        $client->request('GET', self::API_URL, $query);
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{0: User, 1: string} */
    private function seed(): array
    {
        $owner = UserBuilder::aUser()->withEmail('me-sku@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $listing = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('SKU-991')->withName('Платье')->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->persist($listing);
        $em->flush();

        return [$owner, (string) $listing->getId()];
    }

    private function line(string $date, ?string $listingId, string $measure, string $level, int $amount, ?int $qty = null, ?string $allocationKey = null): void
    {
        static::getContainer()->get(Connection::class)->insert('me_day_line', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY_ID, 'channel' => 'ozon', 'connection_ref' => 'cabinet-1',
            'operation_date' => $date, 'listing_id' => $listingId, 'measure' => $measure, 'level' => $level, 'amount_minor' => $amount, 'quantity' => $qty,
            'allocation_key' => $allocationKey,
        ]);
    }

    private function day(string $date, string $connection = 'cabinet-1'): void
    {
        static::getContainer()->get(Connection::class)->insert('me_day', [
            'company_id' => self::COMPANY_ID, 'channel' => 'ozon', 'connection_ref' => $connection, 'operation_date' => $date, 'rules_version' => 'economics-1',
            'canon_minor' => 0, 'unallocated_minor' => 0, 'cost_price_minor' => 0, 'without_cost_price' => 0, 'line_count' => 0, 'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00',
        ]);
    }
}
