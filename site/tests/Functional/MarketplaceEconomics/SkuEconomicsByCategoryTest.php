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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Режим «По категориям»: Ozon и WB одной категории — одна строка, проценты из сумм,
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

    public function testGroupsByTagCountListingInEachOwnTagAndTotalWithoutRepeats(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $this->login($client, $owner);
        $skuTotal = $this->totalsRow($client->request('GET', self::URL, self::PERIOD), 'Итого');

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['group' => 'tag']);
        self::assertResponseIsSuccessful();
        $groups = $crawler->filter('[data-economics-table] tbody tr[data-tag-group]');
        self::assertSame(['Лето', 'Акция', 'Без тегов'], $groups->each(static fn (Crawler $r): string => trim($r->filter('td')->eq(0)->filter('a, strong')->text())));
        // OZ-1 (1 000) — и в «Лете», и в «Акции»; итог считает его один раз.
        self::assertSame(['1 500,00', '1 000,00', '2 000,00'], $groups->each(fn (Crawler $r): string => $this->cell($r, 'revenue')));
        self::assertSame($skuTotal, $this->totalsRow($crawler, 'Итого'));
        self::assertCount(0, $crawler->filter('[data-economics-table] tbody tr:not(.me-totals):not([data-tag-group])'));

        $summerLink = urldecode((string) $groups->eq(0)->filter('a')->attr('href'));
        self::assertStringContainsString('tags[0]='.self::TAG_SUMMER, $summerLink);
        self::assertStringNotContainsString('group=', $summerLink);
        self::assertCount(0, $groups->eq(2)->filter('a'));
        self::assertSame('Теги', trim($crawler->filter('[data-economics-table] thead th')->first()->text()));
        self::assertStringContainsString('входит в каждую свою группу', $this->text($crawler->filter('[data-economics-note]')));
        self::assertSame('По тегам', trim($crawler->filter('[data-economics-filters] .vf-seg[aria-label="Группировка"] a.active[aria-current="true"]')->text()));

        $byCategory = $client->request('GET', self::URL, self::PERIOD + ['group' => 'category']);
        self::assertStringNotContainsString('входит в каждую свою группу', $this->text($byCategory->filter('[data-economics-note]')));
    }

    public function testApiGroupsFiltersAndListingColumnsMatchPage(): void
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

    public function testRowsShowCategoryAndTagsColumns(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $this->login($client, $owner);

        $crawler = $client->request('GET', self::URL, self::PERIOD);
        self::assertResponseIsSuccessful();
        self::assertSame('Листинг', trim($crawler->filter('th.me-col-group[data-columns="category tags"]')->text()));
        self::assertSame(['Платья', 'Акция, Лето'], [$this->cell($this->skuRow($crawler, 'OZ-1'), 'category'), $this->cell($this->skuRow($crawler, 'OZ-1'), 'tags')]);
        self::assertSame(['Платья', ''], [$this->cell($this->skuRow($crawler, 'WB-1'), 'category'), $this->cell($this->skuRow($crawler, 'WB-1'), 'tags')]);
        self::assertSame(['', 'Лето'], [$this->cell($this->skuRow($crawler, 'OZ-2'), 'category'), $this->cell($this->skuRow($crawler, 'OZ-2'), 'tags')]);
        self::assertSame(['', ''], [$this->totalsRow($crawler, 'Итого')['category'], $this->totalsRow($crawler, 'Итого')['tags']]);
        self::assertCount(1, $crawler->filter('[data-economics-columns] input[value="tags"]:not([disabled])'));
    }

    public function testSeveralCategoriesLegacyScalarAndUnknownCategory(): void
    {
        $client = static::createClient();
        [$owner, $dressesId] = $this->seed();
        $this->login($client, $owner);

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['category' => [$dressesId, 'none']]);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-economics-table] tbody tr:not(.me-totals)'));
        self::assertSame('3 500,00', $this->totalsRow($crawler, 'Итого по выбранным')['revenue']);
        self::assertCount(2, $crawler->filter('[data-economics-filter="category"] input[name="category[]"][checked]'));
        self::assertSame('Категории: 2', trim($crawler->filter('[data-economics-filter="category"] .vf-ops-pill.active')->text()));

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['category' => 'none']);
        self::assertSame('500,00', $this->totalsRow($crawler, 'Итого по выбранным')['revenue']);
        self::assertSame('Категория: Без категории', trim($crawler->filter('[data-economics-filter="category"] .vf-ops-pill.active')->text()));
        self::assertSame(['none'], $crawler->filter('[data-economics-filter="category"] input[name="category[]"][checked]')->extract(['value']));

        $client->request('GET', self::URL, self::PERIOD + ['category' => ['not-a-uuid']]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTagsModeAnyOrAll(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $this->login($client, $owner);
        $tags = ['tags' => [self::TAG_SUMMER, self::TAG_SALE]];

        $any = $client->request('GET', self::URL, self::PERIOD + $tags);
        self::assertSame('1 500,00', $this->totalsRow($any, 'Итого по выбранным')['revenue']);
        self::assertCount(1, $any->filter('[data-economics-filter="tags"] input[type="radio"][name="tags_mode"][value="any"][checked]'));

        $all = $client->request('GET', self::URL, self::PERIOD + $tags + ['tags_mode' => 'all']);
        self::assertSame('1 000,00', $this->totalsRow($all, 'Итого по выбранным')['revenue']);
        self::assertCount(1, $all->filter('[data-economics-table] tbody tr:not(.me-totals)'));
        self::assertCount(1, $all->filter('[data-economics-filter="tags"] input[type="radio"][name="tags_mode"][value="all"][checked]'));

        // Чужой тег в фильтре ничего не открывает.
        $foreign = $client->request('GET', self::URL, self::PERIOD + ['tags' => [self::TAG_FOREIGN]]);
        self::assertSame('0,00', $this->totalsRow($foreign, 'Итого по выбранным')['revenue']);
    }

    public function testFilterBarPillsKeepOtherFiltersAndAppliedChipsResetThem(): void
    {
        $client = static::createClient();
        [$owner, $dressesId] = $this->seed();
        $this->login($client, $owner);
        $params = self::PERIOD + ['channel' => 'ozon', 'category' => [$dressesId], 'tags' => [self::TAG_SUMMER, self::TAG_SALE], 'tags_mode' => 'all', 'q' => 'OZ', 'group' => 'category', 'alloc' => '0', 'sort' => 'revenue', 'page' => '1'];

        $crawler = $client->request('GET', self::URL, $params);
        self::assertResponseIsSuccessful();
        $bar = $crawler->filter('.card > .vf-card-bar[data-economics-filters]');
        self::assertCount(1, $bar);
        // Выбор применяется сразу: ни select'ов, ни общей кнопки «Показать».
        self::assertCount(0, $bar->filter('select'));
        self::assertCount(0, $bar->filter('button:contains("Показать")'));

        $pill = static fn (string $name): string => trim($bar->filter(sprintf('[data-economics-filter="%s"] .vf-ops-pill.active', $name))->text());
        self::assertSame('Канал: Ozon', $pill('channel'));
        self::assertSame('Категория: Платья', $pill('category'));
        self::assertSame('Теги: все 2', $pill('tags'));

        // Пункт пилюли меняет только свой параметр и сбрасывает страницу.
        $wb = $bar->filter('[data-economics-filter="channel"] a.dropdown-item')->reduce(static fn (Crawler $a): bool => 'WB' === trim($a->text()));
        self::assertEquals(['channel' => 'wildberries'] + array_diff_key($params, ['page' => true]), $this->query($wb));
        self::assertSame('Ozon', trim($bar->filter('[data-economics-filter="channel"] a.dropdown-item[aria-current="true"]')->text()));

        // Окно с флажками: отмеченные значения, остальные фильтры — скрытыми полями.
        $category = $bar->filter('[data-economics-filter="category"] form');
        self::assertSame([$dressesId], $category->filter('input[name="category[]"][checked]')->extract(['value']));
        self::assertCount(1, $category->filter('input[type="hidden"][name="tags[]"][value="'.self::TAG_SUMMER.'"]'));
        self::assertCount(0, $category->filter('input[type="hidden"][name^="category"]'));
        self::assertCount(0, $category->filter('input[type="hidden"][name="page"]'));
        $tags = $bar->filter('[data-economics-filter="tags"] form');
        self::assertCount(2, $tags->filter('input[name="tags[]"][checked]'));
        self::assertCount(1, $tags->filter('input[type="radio"][name="tags_mode"][value="all"][checked]'));

        // Группировка и разнесение — вид отчёта, а не фильтр: в «Применено» их нет, «Сбросить всё» их сохраняет.
        self::assertSame('По категориям', trim($bar->filter('.vf-seg[aria-label="Группировка"] a.active')->text()));
        // Выключенный переключатель отправляет alloc=0 скрытым полем перед флажком и несёт остальные фильтры.
        $alloc = $bar->filter('form[data-autosubmit]');
        self::assertCount(1, $alloc->filter('input[type="hidden"][name="alloc"][value="0"] + label input[type="checkbox"][role="switch"][name="alloc"][value="1"]:not([checked])'));
        self::assertCount(1, $alloc->filter('input[type="hidden"][name="q"][value="OZ"]'));
        self::assertCount(0, $alloc->filter('input[type="hidden"][name="page"]'));
        $applied = $crawler->filter('[data-economics-applied]');
        self::assertSame(['Поиск: OZ', 'Канал: Ozon', 'Категория: Платья', 'Теги: все 2'], $applied->filter('.vf-chip')->each(fn (Crawler $c): string => $this->text($c)));
        self::assertEquals(array_diff_key($params, ['q' => true, 'page' => true]), $this->query($applied->filter('.vf-chip a')->first()));
        self::assertEquals(array_diff_key($params, ['tags' => true, 'tags_mode' => true, 'page' => true]), $this->query($applied->filter('.vf-chip a')->last()));
        self::assertEquals(self::PERIOD + ['group' => 'category', 'alloc' => '0', 'sort' => 'revenue'], $this->query($applied->filter('a:contains("Сбросить всё")')));

        // Без фильтров: пилюли не подсвечены, строки «Применено» нет, разнесение включено.
        $plain = $client->request('GET', self::URL, self::PERIOD);
        self::assertCount(1, $plain->filter('[data-economics-filter="connection"] .vf-ops-pill'));
        self::assertCount(0, $plain->filter('[data-economics-filters] .vf-ops-pill.active'));
        self::assertCount(0, $plain->filter('[data-economics-applied]'));
        self::assertCount(1, $plain->filter('[data-economics-filters] input[role="switch"][name="alloc"][checked]'));
        // Ряды: пресеты периода и сегмент вида — в первом; диапазон дат и поиск — во втором; пилюли — в третьем.
        $rows = $plain->filter('[data-economics-filters] > .vf-card-bar__row');
        self::assertCount(3, $rows);
        self::assertCount(1, $rows->eq(0)->filter('.vf-seg[aria-label="Период"] + .vf-seg[aria-label="Группировка"]'));
        self::assertCount(0, $rows->eq(0)->filter('.vf-ops-range, form[role="search"]'));
        self::assertCount(1, $rows->eq(1)->filter('.dropdown > .vf-ops-range'));
        self::assertCount(1, $rows->eq(1)->filter('.dropdown + form[role="search"]'));
        self::assertCount(4, $rows->eq(2)->filter('[data-economics-filter]'));

        // Поиск «0» — тоже фильтр.
        $zero = $client->request('GET', self::URL, self::PERIOD + ['q' => '0']);
        self::assertSame(['Поиск: 0'], $zero->filter('[data-economics-applied] .vf-chip')->each(fn (Crawler $c): string => $this->text($c)));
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

    public function testGroupsByCategoryAndTotalsMatchSkuMode(): void
    {
        $client = static::createClient();
        [$owner, $dressesId] = $this->seed();
        $this->login($client, $owner);

        $bySku = $client->request('GET', self::URL, self::PERIOD);
        self::assertResponseIsSuccessful();
        $skuTotal = $this->totalsRow($bySku, 'Итого');

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['group' => 'category']);
        self::assertResponseIsSuccessful();

        $groups = $crawler->filter('[data-economics-table] tbody tr[data-category-group]');
        self::assertSame(['Платья', 'Без категории'], $groups->each(static fn (Crawler $r): string => trim($r->filter('td')->eq(0)->filter('a')->text())));
        self::assertSame('3 000,00', $this->cell($groups->eq(0), 'revenue'));
        self::assertSame('500,00', $this->cell($groups->eq(1), 'revenue'));
        // СМ1 % группы = (3 000 − 400) / 3 000, а не среднее 90 % и 85 %
        self::assertSame('86,7 %', $this->cell($groups->eq(0), 'md1Pct'));
        self::assertStringContainsString(
            'category='.$dressesId,
            (string) $groups->eq(0)->filter('a')->attr('href'),
        );

        self::assertSame('-50,00', $this->totalsRow($crawler, 'Нераспределено')['full']);
        self::assertSame($skuTotal, $this->totalsRow($crawler, 'Итого'));
        self::assertSame('3 050,00', $skuTotal['full']);
        self::assertStringContainsString('Доля выручки с категорией: 85,7 %', $this->text($crawler->filter('[data-economics-note]')));
    }

    public function testCategoryFilterNarrowsRowsAndTotal(): void
    {
        $client = static::createClient();
        [$owner, $dressesId] = $this->seed();
        $this->login($client, $owner);

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['category' => $dressesId]);
        self::assertCount(2, $crawler->filter('[data-economics-table] tbody tr:not(.me-totals)'));
        self::assertSame('3 000,00', $this->totalsRow($crawler, 'Итого по выбранным')['revenue']);

        $crawler = $client->request('GET', self::URL, self::PERIOD + ['category' => 'none', 'group' => 'category']);
        self::assertSame(['Без категории'], $crawler->filter('tr[data-category-group]')->each(static fn (Crawler $r): string => trim($r->filter('td')->eq(0)->filter('a')->text())));
        self::assertSame('500,00', $this->totalsRow($crawler, 'Итого по выбранным')['revenue']);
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
        $this->line('wildberries', $wbId, 'cost_price', 'cost_price', -12000, 2);
        $this->line('wildberries', $wbId, 'logistics_to', 'md1', -2100);
        $this->line('wildberries', $wbId, 'ads_cpc', 'md2', -1800);
        $this->login($client, $owner);

        $columns = ['costPricePerUnit', 'logisticsPerUnit', 'cacPerUnit', 'averageCheck'];
        $byCategory = $client->request('GET', self::URL, self::PERIOD + ['group' => 'category']);
        self::assertSame('—', $this->cell($byCategory->filter('tr[data-category-group]')->first(), 'abcRevenue'));
        $group = $byCategory->filter(sprintf('tr[data-category-group="%s"]', $category));
        self::assertSame(['60,00', '15,00', '9,00', '1 000,00'], array_map(fn (string $col): string => $this->cell($group, $col), $columns));

        self::assertSame('833,33', $this->totalsRow($byCategory, 'Итого')['averageCheck']);

        $bySku = $client->request('GET', self::URL, self::PERIOD + ['alloc' => '0']);
        $header = $bySku->filter('th[data-column="cacPerUnit"] + th[data-column="averageCheck"]');
        self::assertSame('Ср. чек', $header->text());
        $returned = $bySku->filter('tbody tr')->reduce(static fn (Crawler $row): bool => str_contains($row->text(), 'OZ-1'));
        self::assertSame('C', $this->cell($returned, 'abcRevenue'));
        self::assertCount(0, $bySku->filter('[data-column="abcProfit"]'));
        self::assertSame(['—', '—', '—', '—'], array_map(fn (string $col): string => $this->cell($returned, $col), $columns));

        $client->request('GET', self::URL, self::PERIOD + ['group' => 'category', 'format' => 'xlsx']);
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
        self::assertSame(['CAC/ед., ₽', 'Ср. чек, ₽'], \array_slice($rows[1], -2));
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
        self::assertSame(['OZ-2', 'Носки', 'B', 'Ozon'], \array_slice($rows[2], 0, 4));
        self::assertSame('Итого', $rows[3][0]);
        self::assertSame('', $rows[3][2]);
        self::assertSame(['Ср. чек, ₽'], \array_slice($rows[1], -1));
        self::assertSame([500], \array_slice($rows[2], -1));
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

    /** @return array<array-key, mixed> параметры запроса ссылки */
    private function query(Crawler $link): array
    {
        parse_str((string) parse_url((string) $link->attr('href'), \PHP_URL_QUERY), $query);

        return $query;
    }

    private function login(KernelBrowser $client, User $owner): void
    {
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
    }

    /**
     * @return array<string, string> column id → значение строки итогов
     */
    private function totalsRow(Crawler $crawler, string $label): array
    {
        $row = $crawler->filter('tr.me-totals')->reduce(static fn (Crawler $r): bool => trim($r->filter('td')->first()->text()) === $label);
        self::assertCount(1, $row, $label);
        $values = [];
        $row->filter('td[data-column]')->each(function (Crawler $td) use (&$values): void {
            $values[(string) $td->attr('data-column')] = $this->text($td);
        });

        return $values;
    }

    private function skuRow(Crawler $crawler, string $sku): Crawler
    {
        $row = $crawler->filter('[data-economics-table] tbody tr:not(.me-totals)')->reduce(static fn (Crawler $r): bool => str_contains($r->filter('td')->first()->text(), $sku));
        self::assertCount(1, $row, $sku);

        return $row;
    }

    private function cell(Crawler $row, string $column): string
    {
        return $this->text($row->filter(sprintf('td[data-column="%s"]', $column)));
    }

    private function text(Crawler $node): string
    {
        return trim(str_replace(["\u{a0}", "\u{202f}", '−'], [' ', ' ', '-'], $node->text()));
    }
}
