<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceEconomics;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Application\Service\SkuEconomicsReportBuilder;
use App\MarketplaceEconomics\Infrastructure\Export\SkuEconomicsXlsxExporter;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingCategoryBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingTagBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use OpenSpout\Reader\XLSX\Reader;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Категории и теги листингов в отчёте: группы, фильтры, колонки строки, xlsx и справочники для острова.
 * «По категориям»: Ozon и WB одной категории — одна строка, проценты из сумм,
 * Σ категорий + «Без категории» + «Нераспределено» = итог кабинета.
 *
 * Данные: «Платья» — Ozon (выручка 1 000, комиссия 100) и WB (2 000, 300);
 * без категории — 500; затрата кабинета без товара — 50.
 */
final class SkuEconomicsByCategoryTest extends WebTestCaseBase
{
    private const URL = '/marketplace/economics';
    private const API_URL = '/api/marketplace-economics/sku';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000c01';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000000c02';
    private const PERIOD = ['from' => '2026-11-10', 'to' => '2026-11-11'];
    private const TAG_SUMMER = '11111111-1111-1111-1111-0000000007a1';
    private const TAG_SALE = '11111111-1111-1111-1111-0000000007a2';
    private const TAG_FOREIGN = '11111111-1111-1111-1111-0000000007a3';

    public function testRevenueSharesForSkuGroupsAndExport(): void
    {
        $client = static::createClient();
        [$owner, , $id] = $this->seed();
        $this->login($client, $owner);
        $this->line('ozon', $id, 'spp', 'info', 20000);
        $this->line('ozon', $id, 'cost_price_return', 'cost_price', 3500, 1);
        $this->line('ozon', $id, 'logistics_to', 'md1', -7000);
        $this->line('ozon', $id, 'logistics_back', 'md1', -10500);
        $this->line('ozon', $id, 'acquiring', 'md1', -14000);
        $this->line('ozon', $id, 'storage', 'md1', 17500);
        $this->line('ozon', $id, 'ads_cpc', 'md2', -21000);
        $this->line('ozon', $id, 'promo_premium', 'md2', -24500);
        $this->line('ozon', $id, 'promo_reviews', 'md2', -28000);

        $report = $this->api($client, self::PERIOD + ['sort' => 'advertisingPct', 'dir' => 'desc']);
        self::assertSame('OZ-1', $report['rows'][0]['sku']);
        self::assertSame(21, $report['rows'][0]['metrics']['advertising_pct']);
        self::assertSame(0, $report['rows'][1]['metrics']['advertising_pct']);
        $grouped = $this->api($client, self::PERIOD + ['group' => 'category', 'sort' => 'commissionPct', 'dir' => 'desc']);
        self::assertSame(13.33, $grouped['groups'][0]['metrics']['commission_pct']);

        $client->request('GET', self::API_URL.'/export', self::PERIOD + ['alloc' => '0']);
        self::assertResponseIsSuccessful();
        $path = (string) tempnam(sys_get_temp_dir(), 'me-shares-');
        file_put_contents($path, (string) $client->getInternalResponse()->getContent());
        $rows = $this->readXlsx($path);
        $total = array_pop($rows);
        self::assertNotNull($total);
        self::assertCount(\count($rows[1]), $total);
        foreach ([
            ['cost_price_returns_pct', 'Возврат себестоимости: возвраты, ₽', 1],
            ['commission_pct', 'Комиссия', 11.43],
            ['logistics_to_pct', 'Логистика туда', 2],
            ['logistics_back_pct', 'Логистика обратно', 3],
            ['acquiring_pct', 'Эквайринг', 4],
            ['other_md1_pct', 'Прочие СМ1', -5],
            ['advertising_pct', 'Реклама, ₽', 6],
            ['subscriptions_pct', 'Подписки, ₽', 7],
            ['other_promotion_pct', 'Прочее продвижение, ₽', 8],
        ] as [$key, $label, $expected]) {
            self::assertSame($expected, $report['total'][$key]);
            self::assertArrayHasKey($key, $report['unallocated']);
            self::assertNull($report['unallocated'][$key]);
            $index = array_search($label, $rows[1], true);
            self::assertIsInt($index);
            self::assertSame(str_replace(', ₽', '', $label).', %', $rows[1][$index + 1]);
            self::assertSame($expected, $total[$index + 1]);
        }
    }

    public function testShellGivesIslandOwnDictionariesPeriodAndRoutes(): void
    {
        $client = static::createClient();
        [$owner, $dressesId] = $this->seed();
        $this->login($client, $owner);

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['group' => 'tag']);
        self::assertResponseIsSuccessful();
        $props = json_decode((string) $crawler->filter('[data-island="marketplace-economics-sku"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);

        // компания страницы — остров шлёт её в API, чтобы не показать отчёт другой компании под этой шапкой
        self::assertSame(self::COMPANY_ID, $props['companyId']);
        // справочники — только своей компании: чужие категория и тег в пилюли не попадают
        self::assertSame([['id' => $dressesId, 'name' => 'Платья']], $props['categories']);
        self::assertEqualsCanonicalizing([['id' => self::TAG_SUMMER, 'name' => 'Лето'], ['id' => self::TAG_SALE, 'name' => 'Акция']], $props['tags']);
        self::assertStringNotContainsString('Чуж', (string) $client->getResponse()->getContent());
        // период по умолчанию считает сервер — тот же, что у API без `from` и `to`
        $today = new \DateTimeImmutable('today');
        self::assertSame([$today->modify('-30 days')->format('Y-m-d'), $today->modify('-1 day')->format('Y-m-d')], [$props['defaultFrom'], $props['defaultTo']]);
        self::assertSame(['ozon' => 'Ozon', 'wildberries' => 'WB'], $props['channelLabels']);
        self::assertSame([
            'api' => self::API_URL,
            'export' => self::API_URL.'/export',
            'dynamics' => '/marketplace/economics/dynamics',
            'plProjection' => '/marketplace/economics/pl',
            'quality' => '/marketplace/economics/quality',
            'selfBuyouts' => '/marketplace/economics/self-buyouts',
            'legacyReport' => '/marketplace-analytics/unit-extended',
            'listings' => '/marketplace/listings',
            'connections' => '/marketplace/connections',
        ], $props['routes']);
    }

    public function testGroupsFiltersAndListingColumns(): void
    {
        $client = static::createClient();
        [$owner, $dressesId] = $this->seed();
        $this->login($client, $owner);
        $names = static fn (array $json): array => array_column($json['groups'], 'name');
        $skus = static fn (array $json): array => array_column($json['rows'], 'sku');

        // по SKU: категория, теги и канал — в строке; чужой тег листинга не виден
        $bySku = $this->api($client, self::PERIOD + ['sort' => 'tags', 'dir' => 'asc']);
        self::assertEqualsCanonicalizing(['ozon', 'wildberries'], $bySku['channels']);
        self::assertSame(['OZ-1', 'OZ-2', 'WB-1'], $skus($bySku), 'листинг без тегов — в конце');
        self::assertSame([['Платья', ['Акция', 'Лето'], 'ozon'], [null, ['Лето'], 'ozon'], ['Платья', [], 'wildberries']], array_map(
            static fn (array $row): array => [$row['category'], $row['tags'], $row['channel']],
            $bySku['rows'],
        ));
        self::assertSame(['-50.00', '3050.00', '3500.00'], [$bySku['unallocated']['full'], $bySku['total']['full'], $bySku['total']['revenue']]);
        self::assertSame('OZ-2', $skus($this->api($client, self::PERIOD + ['sort' => 'category', 'dir' => 'desc']))[2], 'без категории — в конце при любом направлении');

        // по тегам: листинг входит в каждую свою группу, итог считает его один раз
        $byTag = $this->api($client, self::PERIOD + ['group' => 'tag']);
        self::assertSame(['tag', [], 0], [$byTag['group_by'], $byTag['rows'], $byTag['total_rows']]);
        self::assertSame(['Лето', 'Акция', 'Без тегов'], $names($byTag));
        self::assertSame([self::TAG_SUMMER, self::TAG_SALE, null], array_column($byTag['groups'], 'id'));
        self::assertSame([2, 1, 1], array_column($byTag['groups'], 'listings'));
        self::assertSame(['1500.00', '1000.00', '2000.00'], array_map(static fn (array $g): string => $g['metrics']['revenue'], $byTag['groups']));
        self::assertSame($bySku['total'], $byTag['total']);
        self::assertNull($byTag['categorized_revenue_share']);
        // группы — по той же колонке; по колонке листинга — по названию; «Без тегов» последней
        self::assertSame(['Акция', 'Лето', 'Без тегов'], $names($this->api($client, self::PERIOD + ['group' => 'tag', 'sort' => 'revenue', 'dir' => 'asc'])));
        self::assertSame(['Лето', 'Акция', 'Без тегов'], $names($this->api($client, self::PERIOD + ['group' => 'tag', 'sort' => 'title', 'dir' => 'desc'])));
        self::assertSame(['Акция', 'Лето', 'Без тегов'], $names($this->api($client, self::PERIOD + ['group' => 'tag', 'sort' => 'sku', 'dir' => 'asc'])));
        // страница группы не имеет: номер страницы не действует
        self::assertSame(1, $this->api($client, self::PERIOD + ['group' => 'tag', 'page' => '7'])['page']);

        // по категориям: проценты из сумм, Σ групп + «Нераспределено» = итог
        $byCategory = $this->api($client, self::PERIOD + ['group' => 'category']);
        self::assertSame(['Платья', 'Без категории'], $names($byCategory));
        self::assertSame([$dressesId, null], array_column($byCategory['groups'], 'id'));
        self::assertSame(['3000.00', '500.00'], array_map(static fn (array $g): string => $g['metrics']['revenue'], $byCategory['groups']));
        self::assertEquals([86.7, 85.7], [$byCategory['groups'][0]['metrics']['md1_pct'], $byCategory['categorized_revenue_share']]);
        self::assertSame(['-50.00', $bySku['total']], [$byCategory['unallocated']['full'], $byCategory['total']]);

        // фильтр категорий и тегов: итог — Σ выбранных строк, «Нераспределено» нет
        $selected = $this->api($client, self::PERIOD + ['category' => [$dressesId, 'none']]);
        self::assertSame([3, '3500.00', null], [$selected['total_rows'], $selected['total']['revenue'], $selected['unallocated']]);
        self::assertSame('500.00', $this->api($client, self::PERIOD + ['category' => ['none']])['total']['revenue']);
        $dresses = $this->api($client, self::PERIOD + ['category' => [$dressesId]]);
        self::assertSame([2, '3000.00'], [$dresses['total_rows'], $dresses['total']['revenue']]);
        $withoutCategory = $this->api($client, self::PERIOD + ['category' => ['none'], 'group' => 'category']);
        self::assertSame([['Без категории'], '500.00'], [$names($withoutCategory), $withoutCategory['total']['revenue']]);
        self::assertSame('invalid_report_filter', $this->api($client, self::PERIOD + ['category' => ['not-a-uuid']], 422)['error']['code']);
        $tags = ['tags' => [self::TAG_SUMMER, self::TAG_SALE]];
        self::assertSame('1500.00', $this->api($client, self::PERIOD + $tags)['total']['revenue']);
        $all = $this->api($client, self::PERIOD + $tags + ['tags_mode' => 'all']);
        self::assertSame([['OZ-1'], '1000.00'], [$skus($all), $all['total']['revenue']]);
        $foreign = $this->api($client, self::PERIOD + ['tags' => [self::TAG_FOREIGN]]);
        self::assertSame([[], '0.00'], [$foreign['rows'], $foreign['total']['revenue']], 'чужой тег ничего не открывает');
        self::assertSame(['OZ-2'], $skus($this->api($client, self::PERIOD + ['q' => 'носк'])));
        // пустые значения списков — «без фильтра», как после «Сбросить»
        self::assertSame(3, $this->api($client, self::PERIOD + ['tags' => [''], 'category' => ['']])['total_rows']);

        // xlsx — по тем же параметрам
        $client->request('GET', self::API_URL.'/export', self::PERIOD + ['q' => 'OZ-1', 'alloc' => '0']);
        self::assertResponseIsSuccessful();
        // файл удаляется после отправки — читаем отправленное содержимое
        $path = (string) tempnam(sys_get_temp_dir(), 'me-api-');
        file_put_contents($path, (string) $client->getInternalResponse()->getContent());
        $rows = $this->readXlsx($path);
        self::assertSame(['OZ-1', 'Платье Ozon', 'A', 'Ozon', 'Платья', 'Акция, Лето'], \array_slice($rows[2], 0, 6));
    }

    public function testXlsxByTagListsEachListingOnce(): void
    {
        static::createClient();
        $this->seed();
        $container = static::getContainer();
        $report = $container->get(SkuEconomicsReportBuilder::class)->build(self::COMPANY_ID, new SkuEconomicsFilter(
            new \DateTimeImmutable(self::PERIOD['from']), new \DateTimeImmutable(self::PERIOD['to']), byTag: true,
        ));
        self::assertSame('tag', $report->groupBy);
        $rows = $this->readXlsx($container->get(SkuEconomicsXlsxExporter::class)->writeFile($report, true));

        self::assertSame('SKU', $rows[1][0]);
        $body = \array_slice($rows, 2);
        $skus = array_column($body, 0);
        sort($skus);
        self::assertSame(['OZ-1', 'OZ-2', 'WB-1', 'Итого', 'Нераспределено'], $skus);
        $revenue = array_search('Выручка', $rows[1], true);
        self::assertIsInt($revenue);
        $last = array_pop($body);
        self::assertNotNull($last);
        self::assertEqualsWithDelta(3500.0, $last[$revenue] ?? null, 0.001);
    }

    public function testXlsxHasCategoryAndTagsAfterChannel(): void
    {
        static::createClient();
        $this->seed();
        $container = static::getContainer();
        $report = $container->get(SkuEconomicsReportBuilder::class)->build(self::COMPANY_ID, new SkuEconomicsFilter(
            new \DateTimeImmutable(self::PERIOD['from']), new \DateTimeImmutable(self::PERIOD['to']), search: 'OZ-1', allocated: false,
        ));
        $rows = $this->readXlsx($container->get(SkuEconomicsXlsxExporter::class)->writeFile($report, false));

        self::assertSame(['SKU', 'Название', 'ABC оборот', 'Канал', 'Категория', 'Теги'], \array_slice($rows[1], 0, 6));
        self::assertSame(['OZ-1', 'Платье Ozon', 'A', 'Ozon', 'Платья', 'Акция, Лето'], \array_slice($rows[2], 0, 6));
        self::assertSame(['Итого', '', '', '', '', ''], \array_slice($rows[3], 0, 6));
    }

    public function testAbcClassesUseSelectedListingsBeforeSearchAndOnlyAllocatedFullProfit(): void
    {
        static::createClient();
        [, , $ozon, $wb] = $this->seed();
        $this->line('ozon', $ozon, 'return', 'revenue', -100000, 1);
        $this->line('wildberries', $wb, 'overhead_share', 'overhead', -170000);
        $this->line('ozon', null, 'sale', 'revenue', 900000, 1);
        $builder = static::getContainer()->get(SkuEconomicsReportBuilder::class);
        $from = new \DateTimeImmutable(self::PERIOD['from']);
        $to = new \DateTimeImmutable(self::PERIOD['to']);

        $report = $builder->build(self::COMPANY_ID, new SkuEconomicsFilter($from, $to));
        $classes = [];
        foreach ($report->rows as $row) {
            $classes[$row->sku] = [$row->abcRevenue->value, $row->abcProfit?->value];
        }
        self::assertSame(['A', 'D'], $classes['WB-1']);
        self::assertSame(['B', 'A'], $classes['OZ-2']);
        self::assertSame(['C', 'D'], $classes['OZ-1']);

        $search = $builder->build(self::COMPANY_ID, new SkuEconomicsFilter($from, $to, search: 'OZ-2', allocated: false));
        self::assertCount(1, $search->rows);
        self::assertSame('B', $search->rows[0]->abcRevenue->value);
        self::assertNull($search->rows[0]->abcProfit);

        $category = $builder->build(self::COMPANY_ID, new SkuEconomicsFilter($from, $to, categories: ['none']));
        self::assertSame('A', $category->rows[0]->abcRevenue->value);
    }

    public function testXlsxByCategoryHasCategoryColumnAndSameTotal(): void
    {
        $client = static::createClient();
        [$owner, $category, $ozonId, $wbId] = $this->seed();
        $this->line('ozon', $ozonId, 'return', 'revenue', -100000, 1);
        $this->line('ozon', $ozonId, 'logistics_back', 'md1', -900);
        $this->line('wildberries', $wbId, 'cost_price', 'cost_price', -16000, 2);
        $this->line('wildberries', $wbId, 'cost_price_return', 'cost_price', 4000, 1);
        $this->line('wildberries', $wbId, 'logistics_to', 'md1', -2100);
        $this->line('wildberries', $wbId, 'ads_cpc', 'md2', -1800);
        $this->login($client, $owner);

        $perUnit = static fn (array $metrics): array => [$metrics['cost_price_per_unit'], $metrics['logistics_per_unit'], $metrics['cac_per_unit'], $metrics['average_check']];
        $byCategory = $this->api($client, self::PERIOD + ['group' => 'category']);
        self::assertSame([$category, null], array_column($byCategory['groups'], 'id'));
        self::assertSame(6, $byCategory['groups'][0]['metrics']['cost_price_sold_pct']);
        self::assertSame(4.8, $byCategory['total']['cost_price_sold_pct']);
        $sorted = $this->api($client, self::PERIOD + ['sort' => 'costPriceSoldPct', 'dir' => 'desc']);
        self::assertSame(6, $sorted['rows'][0]['metrics']['cost_price_sold_pct']);
        self::assertSame(['60.00', '15.00', '9.00', '1000.00'], $perUnit($byCategory['groups'][0]['metrics']));
        self::assertSame('833.33', $byCategory['total']['average_check']);

        // SKU с возвратом на всю продажу: проданных единиц нет — значений на единицу нет; без разнесения — только класс оборота
        $returned = array_values(array_filter($this->api($client, self::PERIOD + ['alloc' => '0'])['rows'], static fn (array $row): bool => 'OZ-1' === $row['sku']));
        self::assertCount(1, $returned);
        self::assertSame(['C', null], [$returned[0]['abc_revenue'], $returned[0]['abc_profit']]);
        self::assertSame([null, null, null, null], $perUnit($returned[0]['metrics']));

        $client->request('GET', self::API_URL.'/export', self::PERIOD + ['group' => 'category']);
        self::assertResponseIsSuccessful();
        self::assertInstanceOf(BinaryFileResponse::class, $client->getResponse());

        // Файл ответа удаляется после отправки — тот же отчёт пишем экспортёром напрямую.
        $container = static::getContainer();
        $report = $container->get(SkuEconomicsReportBuilder::class)->build(self::COMPANY_ID, new SkuEconomicsFilter(
            new \DateTimeImmutable(self::PERIOD['from']), new \DateTimeImmutable(self::PERIOD['to']), byCategory: true,
        ));
        $path = $container->get(SkuEconomicsXlsxExporter::class)->writeFile($report, true);

        $rows = $this->readXlsx($path);

        self::assertSame('Категория', $rows[1][0]);
        self::assertSame(['SKU', 'Название', 'ABC оборот', 'ABC СМ3', 'Канал'], \array_slice($rows[1], 1, 5));
        $body = \array_slice($rows, 2);
        self::assertSame(['Платья', 'Платья', 'Без категории', 'Нераспределено', 'Итого'], array_column($body, 0));
        $revenue = array_search('Выручка', $rows[1], true);
        self::assertIsInt($revenue);
        $last = array_pop($body);
        self::assertNotNull($last);
        self::assertEqualsWithDelta(2500.0, $last[$revenue] ?? null, 0.001);
        $returnedRows = array_values(array_filter($body, static fn (array $row): bool => 'OZ-1' === $row[1]));
        self::assertCount(1, $returnedRows);
        self::assertSame(['C', 'D'], \array_slice($returnedRows[0], 3, 2));
        self::assertSame(['', ''], \array_slice($last, 3, 2));
        self::assertCount(\count($rows[1]), $last);
        foreach (['Артикул', 'Остаток, шт.', 'Остаток, ₽', 'Подписки, ₽', 'Прочее продвижение, ₽', 'Статьи затрат МП, ₽', 'ROI, %', 'СМ3/ед., ₽'] as $label) {
            self::assertContains($label, $rows[1]);
        }
        foreach (['Возвраты, ₽' => -1000, 'Затраты МП, ₽' => -498, 'Реклама, ₽' => -18, 'Комиссия/ед., ₽' => 133.33] as $label => $expected) {
            $index = array_search($label, $rows[1], true);
            self::assertIsInt($index);
            self::assertSame($expected, $last[$index]);
        }
        self::assertSame(['CAC/ед., ₽', 'Ср. чек, ₽', 'Самовыкупы, шт.', 'Самовыкупы, ₽', 'Самовыкуп/ед., ₽', 'Доля самовыкупов, %', 'Возврат товара выкупом, ₽'], \array_slice($rows[1], -7));
        $cost = array_map(static fn (string $header): mixed => $last[(int) array_search($header, $rows[1], true)],
            ['Себестоимость продаж, ₽', 'Возврат себестоимости: возвраты, ₽', 'Возврат себестоимости: самовыкупы, ₽', 'Себестоимость']);
        self::assertEquals($cost[3], $cost[0] + $cost[1] + $cost[2], 'части себестоимости в сумме дают итог');
        self::assertLessThan(0, $cost[0]);
        $share = array_search('Себес. %', $rows[1], true);
        self::assertIsInt($share);
        self::assertSame('Себестоимость продаж, ₽', $rows[1][$share - 1]);
        self::assertSame(4.8, $last[$share]);
        self::assertSame('—', $returnedRows[0][$share]);
        foreach (['Себест./ед., ₽' => 40, 'Логист./ед., ₽' => 10, 'CAC/ед., ₽' => 6, 'Ср. чек, ₽' => 833.33] as $header => $expected) {
            $index = array_search($header, $rows[1], true);
            self::assertIsInt($index);
            self::assertSame($expected, $last[$index]);
            self::assertSame('', $returnedRows[0][$index]);
        }
    }

    public function testXlsxWithoutAllocationShowsOnlyRevenueClassAfterTitle(): void
    {
        static::createClient();
        $this->seed();
        $container = static::getContainer();
        $report = $container->get(SkuEconomicsReportBuilder::class)->build(self::COMPANY_ID, new SkuEconomicsFilter(
            new \DateTimeImmutable(self::PERIOD['from']), new \DateTimeImmutable(self::PERIOD['to']), search: 'OZ-2', allocated: false,
        ));
        $rows = $this->readXlsx($container->get(SkuEconomicsXlsxExporter::class)->writeFile($report, false));

        self::assertSame(['SKU', 'Название', 'ABC оборот', 'Канал'], \array_slice($rows[1], 0, 4));
        self::assertNotContains('ABC СМ3', $rows[1]);
        self::assertNotContains('ROI, %', $rows[1]);
        self::assertNotContains('СМ3/ед., ₽', $rows[1]);
        self::assertContains('СМ2/ед., ₽', $rows[1]);
        self::assertSame(['OZ-2', 'Носки', 'B', 'Ozon'], \array_slice($rows[2], 0, 4));
        self::assertSame('Итого', $rows[3][0]);
        self::assertSame('', $rows[3][2]);
        self::assertSame(['Ср. чек, ₽', 'Самовыкупы, шт.', 'Самовыкупы, ₽', 'Самовыкуп/ед., ₽', 'Доля самовыкупов, %', 'Возврат товара выкупом, ₽'], \array_slice($rows[1], -6));
        $marketplaceView = $this->readXlsx($container->get(SkuEconomicsXlsxExporter::class)->writeFile($report, false, false));
        self::assertSame(['Ср. чек, ₽'], \array_slice($marketplaceView[1], -1), '«как в отчёте МП» — без колонок самовыкупов');
        self::assertCount(\count($marketplaceView[1]), $marketplaceView[2]);
        self::assertNotContains('Возврат себестоимости: самовыкупы, ₽', $marketplaceView[1]);
        self::assertContains('Возврат себестоимости: возвраты, ₽', $marketplaceView[1]);
        // без самовыкупов: 0 штук, 0 ₽, на единицу — пусто, доля — 0 % при продажах
        self::assertSame([500, 0, 0, '', 0, 0], \array_slice($rows[2], -6));
    }

    /** @return list<array<int, mixed>> */
    private function readXlsx(string $path): array
    {
        $rows = [];
        $reader = new Reader();
        $reader->open($path);
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($path);

        return $rows;
    }

    /**
     * @return array{User, string, string, string}
     */
    private function seed(): array
    {
        $owner = UserBuilder::aUser()->withEmail('me-category@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $foreignOwner = UserBuilder::aUser()->withIndex(905)->withEmail('me-category-foreign@example.test')->build();
        $foreign = CompanyBuilder::aCompany()->withId(self::OTHER_COMPANY_ID)->withOwner($foreignOwner)->build();
        $dresses = MarketplaceListingCategoryBuilder::aCategory()->forCompanyId(self::COMPANY_ID)->withName('Платья')->build();
        $foreignCategory = MarketplaceListingCategoryBuilder::aCategory()->forCompanyId(self::OTHER_COMPANY_ID)->withName('Чужая')->build();
        $ozon = $this->listing($company, MarketplaceType::OZON, 'OZ-1', 'Платье Ozon');
        $wb = $this->listing($company, MarketplaceType::WILDBERRIES, 'WB-1', 'Платье WB');
        $plain = $this->listing($company, MarketplaceType::OZON, 'OZ-2', 'Носки');

        $em = $this->em();
        foreach ([$owner, $company, $foreignOwner, $foreign, $dresses, $foreignCategory, $ozon, $wb, $plain] as $entity) {
            $em->persist($entity);
        }
        $em->flush();

        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement(
            "UPDATE marketplace_listings SET category_id = ?, category_source = 'manual' WHERE id IN (?, ?)",
            [$dresses->getId(), $ozon->getId(), $wb->getId()],
        );
        // Теги: «Лето» — OZ-1 и OZ-2, «Акция» — OZ-1; чужой тег на OZ-1 не должен попасть в отчёт.
        foreach ([[self::TAG_SUMMER, self::COMPANY_ID, 'Лето'], [self::TAG_SALE, self::COMPANY_ID, 'Акция'], [self::TAG_FOREIGN, self::OTHER_COMPANY_ID, 'Чужой']] as [$tagId, $tagCompany, $tagName]) {
            $em->persist(MarketplaceListingTagBuilder::aTag()->withId($tagId)->forCompanyId($tagCompany)->withName($tagName)->build());
        }
        $em->flush();
        foreach ([[$ozon, self::TAG_SUMMER, self::COMPANY_ID], [$plain, self::TAG_SUMMER, self::COMPANY_ID], [$ozon, self::TAG_SALE, self::COMPANY_ID], [$ozon, self::TAG_FOREIGN, self::OTHER_COMPANY_ID]] as [$listing, $tagId, $tagCompany]) {
            $db->insert('marketplace_listing_tag_assignments', ['listing_id' => $listing->getId(), 'tag_id' => $tagId, 'company_id' => $tagCompany, 'created_at' => '2026-11-10 00:00:00']);
        }

        $this->line('ozon', $ozon->getId(), 'sale', 'revenue', 100000, 1);
        $this->line('ozon', $ozon->getId(), 'commission', 'md1', -10000);
        $this->line('wildberries', $wb->getId(), 'sale', 'revenue', 200000, 2);
        $this->line('wildberries', $wb->getId(), 'commission', 'md1', -30000);
        $this->line('ozon', $plain->getId(), 'sale', 'revenue', 50000, 1);
        $this->line('ozon', null, 'subscription', 'overhead', -5000);
        $this->day('ozon');
        $this->day('wildberries');

        return [$owner, $dresses->getId(), $ozon->getId(), $wb->getId()];
    }

    private function listing(Company $company, MarketplaceType $type, string $sku, string $name): MarketplaceListing
    {
        return MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace($type)->withMarketplaceSku($sku)->withName($name)->build();
    }

    private function line(string $channel, ?string $listingId, string $measure, string $level, int $amount, ?int $qty = null): void
    {
        static::getContainer()->get(Connection::class)->insert('me_day_line', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY_ID, 'channel' => $channel, 'connection_ref' => 'cabinet-'.$channel,
            'operation_date' => '2026-11-10', 'listing_id' => $listingId, 'measure' => $measure, 'level' => $level, 'amount_minor' => $amount, 'quantity' => $qty,
            'allocation_key' => null,
        ]);
    }

    private function day(string $channel): void
    {
        static::getContainer()->get(Connection::class)->insert('me_day', [
            'company_id' => self::COMPANY_ID, 'channel' => $channel, 'connection_ref' => 'cabinet-'.$channel, 'operation_date' => '2026-11-10', 'rules_version' => 'economics-1',
            'canon_minor' => 0, 'unallocated_minor' => 0, 'cost_price_minor' => 0, 'without_cost_price' => 0, 'line_count' => 0, 'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00',
        ]);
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

    private function login(KernelBrowser $client, User $owner): void
    {
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
    }
}
