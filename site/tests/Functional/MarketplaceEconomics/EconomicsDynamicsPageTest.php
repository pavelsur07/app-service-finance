<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceEconomics;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Enum\TaxRegime;
use App\Company\Enum\VatMode;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyTaxProfileBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingTagBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class EconomicsDynamicsPageTest extends WebTestCaseBase
{
    private const URL = '/marketplace/economics/dynamics';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000992';

    public function testStepsCoverPeriodAndTotalsMatchSkuReport(): void
    {
        $client = static::createClient();
        [$owner, $listingId] = $this->seed();
        // пн 09.11 и вт 10.11 — одна неделя, пн 16.11 — следующая; без SKU — подписка
        $this->line('2026-11-09', $listingId, 'sale', 'revenue', 100000, 1);
        $this->line('2026-11-10', $listingId, 'sale', 'revenue', 200000, 2);
        $this->line('2026-11-10', $listingId, 'ads_allocated', 'md2', -30000);
        $this->line('2026-11-16', $listingId, 'sale', 'revenue', 50000, 1);
        $this->line('2026-11-16', null, 'subscription', 'overhead', -8000);
        $this->day('2026-11-10');
        static::getContainer()->get(Connection::class)->insert('me_day_line', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => Uuid::uuid7()->toString(), 'channel' => 'ozon', 'connection_ref' => 'foreign-cabinet',
            'operation_date' => '2026-11-10', 'measure' => 'sale', 'level' => 'revenue', 'amount_minor' => 99999999, 'quantity' => 999,
        ]);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-17'];

        $crawler = $client->request('GET', self::URL, $period + ['step' => 'week']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-economics-table] .table.table-vcenter.card-table');
        self::assertSelectorExists('section.card.card-body svg[role="img"]');
        $headers = $crawler->filter('thead th')->each(static fn ($th): string => $th->text());
        self::assertContains('НДС к уплате, ₽', $headers);
        self::assertContains('СМ3, %', $headers);
        $rows = $crawler->filter('tbody tr')->each(static fn ($r): string => $r->text());
        self::assertCount(3, $rows, 'две недели + итог');
        // свежие периоды сверху; неделя обрезана началом периода: 09.11 не входит
        self::assertStringStartsWith('16.11 – 17.11.2026', $rows[0]);
        self::assertStringStartsWith('10.11 – 15.11.2026', $rows[1]);
        self::assertMatchesRegularExpression('/2\s000,00/u', $rows[1]);
        // график — слева направо по времени
        self::assertStringStartsWith('10.11.2026', $crawler->filter('section svg rect title')->first()->text());
        // итог кабинета с нераспределённым: 2000 + 500 − 300 − 80 = 2120 полная
        self::assertStringStartsWith('Итого', $rows[2]);
        self::assertMatchesRegularExpression('/2\s120,00/u', $rows[2]);

        $crawler = $client->request('GET', self::URL, $period + ['step' => 'day', 'q' => 'SKU-992']);
        $rows = $crawler->filter('tbody tr')->each(static fn ($r): string => $r->text());
        self::assertCount(9, $rows, '8 дней, пустые — нулями, + итог');
        self::assertStringStartsWith('17.11.2026', $rows[0]);
        self::assertStringStartsWith('10.11.2026', $rows[7]);
        self::assertStringStartsWith('Итого по выбранным', $rows[8]);
        self::assertMatchesRegularExpression('/2\s200,00/u', $rows[8], 'с поиском — только SKU, без подписки');

        $crawler = $client->request('GET', self::URL, $period + ['step' => 'month', 'alloc' => '0']);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('tbody tr'));
        self::assertStringStartsWith('10.11 – 17.11.2026', $crawler->filter('tbody tr')->first()->text());
        self::assertSelectorNotExists('th:contains("СМ3")');
        self::assertMatchesRegularExpression('/2\s200,00/u', $crawler->filter('tbody tr')->last()->text());

        $client->request('GET', self::URL, $period + ['format' => 'xlsx']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $client->getResponse()->headers->get('Content-Type'));
        $path = (string) tempnam(sys_get_temp_dir(), 'me-dyn-test-');
        file_put_contents($path, (string) $client->getInternalResponse()->getContent());
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($path);
        $first = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $first[] = $row->toArray()[0];
            }
            break;
        }
        $reader->close();
        unlink($path);
        self::assertSame(['10.11.2026', '16.11.2026', 'Итого'], \array_slice($first, 2), 'файл — по возрастанию дат');
    }

    public function testChannelFilterNarrowsSkuAndDynamicsAlike(): void
    {
        $client = static::createClient();
        [$owner, $ozonId] = $this->seed();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertNotNull($company);
        $wb = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace(MarketplaceType::WILDBERRIES)->withMarketplaceSku('NM-992')->withName('Платье')->build();
        $this->em()->persist($wb);
        $this->em()->flush();
        $wbId = (string) $wb->getId();
        $this->line('2026-11-10', $ozonId, 'sale', 'revenue', 100000, 1);
        $this->line('2026-11-10', $wbId, 'sale', 'revenue', 300000, 3, 'wildberries', 'wb-cabinet');
        $this->line('2026-11-11', null, 'subscription', 'overhead', -5000, null, 'wildberries', 'wb-cabinet');
        $this->day('2026-11-10');
        $this->day('2026-11-10', 'wb-cabinet', 'wildberries');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-11'];

        // R1 — с API острова: оба канала в вариантах фильтра, у SKU — свой канал
        $r1 = $this->skuReport($client, $period);
        self::assertEqualsCanonicalizing(['ozon', 'wildberries'], $r1['channels']);
        self::assertSame('wildberries', array_column($r1['rows'], 'channel', 'sku')['NM-992'], 'метка канала у SKU');
        self::assertCount(2, $r1['rows']);

        $r1 = $this->skuReport($client, $period + ['channel' => 'wildberries']);
        self::assertSame(['NM-992'], array_column($r1['rows'], 'sku'), 'Ozon отфильтрован');
        // WB: 3000 выручки − 50 подписки = 2950 полная
        self::assertSame('2950.00', $r1['total']['full']);

        $crawler = $client->request('GET', self::URL, $period + ['channel' => 'wildberries', 'step' => 'week']);
        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/2\s950,00/u', $crawler->filter('tbody tr')->last()->text(), 'итог R2 = R1 канала');

        $crawler = $client->request('GET', self::URL, $period + ['channel' => 'avito']);
        self::assertResponseStatusCodeSame(422);
        // Строка фильтров остаётся и при ошибке: неверный канал снимается чипсом.
        $chip = $crawler->filter('[data-economics-applied] .vf-chip');
        self::assertSame('Канал: avito', trim($chip->text()));
        parse_str((string) parse_url((string) $chip->filter('a')->attr('href'), \PHP_URL_QUERY), $withoutChannel);
        self::assertEquals($period, $withoutChannel);
    }

    public function testVatTotalsMatchSkuReportForEveryStepAcrossMonthsWithDifferentRates(): void
    {
        $client = static::createClient();
        [$owner, $first] = $this->seed();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertNotNull($company);
        $second = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('SKU-992-2')->withName('Юбка')->build();
        $this->em()->persist($second);
        $this->em()->persist(CompanyTaxProfileBuilder::aProfile()->forCompany(self::COMPANY_ID)->with(TaxRegime::USN, VatMode::EXEMPT)->validFrom(null)->build());
        $this->em()->persist(CompanyTaxProfileBuilder::aProfile()->withId('01930000-0000-7000-8000-00000000a002')->forCompany(self::COMPANY_ID)->with(TaxRegime::USN, VatMode::USN_5)->validFrom('2026-12-01')->build());
        $this->em()->flush();
        // пн 30.11 — без НДС; неделя 30.11–06.12 пересекает границу месяцев
        $this->line('2026-11-30', $first, 'sale', 'revenue', 10500, 1);
        // по 10 коп. на SKU: 10 × 5 / 105 → 0 у каждого, сумма шага (20 коп. → 1 коп.) НДС не даёт
        $this->line('2026-12-01', $first, 'sale', 'revenue', 10, 1);
        $this->line('2026-12-01', (string) $second->getId(), 'sale', 'revenue', 10, 1);
        // 210 − 105 СПП = 105 ₽ → НДС 5 ₽
        $this->line('2026-12-02', $first, 'sale', 'revenue', 21000, 1);
        $this->line('2026-12-02', $first, 'spp', 'info', 10500);
        $this->day('2026-12-01');
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $period = ['from' => '2026-11-30', 'to' => '2026-12-02'];

        $vat = static function ($crawler): string {
            $headers = $crawler->filter('thead th')->each(static fn ($th): string => $th->attr('title') ?? $th->text());
            $cell = $crawler->filter('tr.me-totals')->last()->filter('td')->eq((int) array_search('НДС к уплате, ₽', $headers, true));

            return str_replace(["\u{a0}", '−'], [' ', '-'], $cell->text());
        };
        foreach (['day', 'week', 'month'] as $step) {
            self::assertSame('-5,00', $vat($client->request('GET', self::URL, $period + ['step' => $step])), $step);
        }
        self::assertSame('-5.00', $this->skuReport($client, $period)['total']['vat'], 'R1');
    }

    public function testRejectsBadDate(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        $client->request('GET', self::URL, ['from' => '10.11.2026', 'to' => '2026-11-17']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testLegacyShellPreservesStepAndReturnLink(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $this->day('2026-11-10');
        $this->day('2026-11-11', 'cabinet-2');
        $params = ['connection' => 'cabinet-2', 'from' => '2026-11-10', 'to' => '2026-11-18', 'q' => 'SKU-992', 'alloc' => '0', 'step' => 'month', 'page' => '1'];
        $crawler = $client->request('GET', self::URL, $params);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[data-ui-mode="legacy"]');
        self::assertSelectorTextContains('nav[aria-label="Отчёт"] .nav-link.active[aria-current="page"]', 'Динамика');
        // Строка фильтров — та же, что у «По SKU (NEW)»: пресеты периода, пилюли, шаг сегментом.
        self::assertSelectorExists('.card > .vf-card-bar[data-economics-filters]');
        self::assertSelectorNotExists('[data-economics-filters] select');
        self::assertSelectorExists('.vf-seg[aria-label="Период"] a');
        self::assertSelectorTextContains('.vf-ops-range.active', '10.11.2026 — 18.11.2026');
        self::assertSelectorTextContains('.vf-seg[aria-label="Шаг"] a.active[aria-current="true"]', 'По месяцам');
        // Пресеты периода и шаг — в одном ряду; диапазон дат и поиск — в следующем.
        $rows = $crawler->filter('[data-economics-filters] > .vf-card-bar__row');
        self::assertCount(1, $rows->eq(0)->filter('.vf-seg[aria-label="Период"] + .vf-seg[aria-label="Шаг"]'));
        self::assertCount(1, $rows->eq(1)->filter('.dropdown + form[role="search"]'));
        parse_str((string) parse_url((string) $crawler->filter('.vf-seg[aria-label="Шаг"] a')->first()->attr('href'), \PHP_URL_QUERY), $byDay);
        self::assertEquals(['step' => 'day'] + array_diff_key($params, ['page' => true]), $byDay);
        self::assertSelectorTextContains('[data-economics-filter="connection"] .vf-ops-pill.active', 'Кабинет: Нет подключения · net2');
        self::assertSelectorExists('[data-economics-filters] input[role="switch"][name="alloc"]:not([checked])');
        self::assertSame(['Поиск: SKU-992', 'Кабинет: Нет подключения · net2'], $crawler->filter('[data-economics-applied] .vf-chip')->each(static fn ($c): string => trim($c->text())));
        self::assertSelectorExists('input[name="q"][value="SKU-992"]');
        self::assertSelectorExists('input[name="to"][value="2026-11-18"]');
        $href = $crawler->filter('nav[aria-label="Отчёт"] a')->first()->attr('href');
        parse_str((string) parse_url((string) $href, \PHP_URL_QUERY), $query);
        self::assertSame(array_diff_key($params, array_flip(['step', 'page'])), $query);
        self::assertSame(['/marketplace/economics/quality', '/marketplace/economics/self-buyouts'], \array_slice($crawler->filter('nav[aria-label="Отчёт"] a')->each(static fn ($a): string => (string) $a->attr('href')), -2));
    }

    /** Кабинет — подписью: название магазина, иначе площадка с Client-Id; по площадкам; id остаётся только в ссылке. */
    public function testCabinetFilterShowsShopNamesGroupedByMarketplace(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertNotNull($company);
        $ozon = new MarketplaceConnection(Uuid::uuid4()->toString(), $company, MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $ozon->setApiKey('secret');
        $ozon->setClientId('123456');
        $wb = new MarketplaceConnection(Uuid::uuid4()->toString(), $company, MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER);
        $wb->setApiKey('secret');
        $wb->rename('WB Казань');
        $this->em()->persist($ozon);
        $this->em()->persist($wb);
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $this->day('2026-11-10', $ozon->getId());
        $this->day('2026-11-10', $wb->getId(), 'wildberries');

        $crawler = $client->request('GET', self::URL, ['from' => '2026-11-10', 'to' => '2026-11-18', 'connection' => $wb->getId()]);

        self::assertResponseIsSuccessful();
        $menu = $crawler->filter('[data-economics-filter="connection"] .dropdown-menu');
        self::assertSame(['Ozon', 'Wildberries'], $menu->filter('.dropdown-header')->each(static fn ($h): string => trim($h->text())));
        self::assertSame(['Все кабинеты', 'Ozon · 123456', 'WB Казань'], $menu->filter('.vf-ops-pop__list a.dropdown-item')->each(static fn ($a): string => trim($a->text())));
        self::assertStringContainsString('connection='.$wb->getId(), (string) $menu->filter('a[aria-current="true"]')->attr('href'));
        self::assertSelectorTextContains('[data-economics-filter="connection"] .vf-ops-pill.active', 'Кабинет: WB Казань');
        self::assertSame(['Кабинет: WB Казань'], $crawler->filter('[data-economics-applied] .vf-chip')->each(static fn ($c): string => trim($c->text())));
        // у Ozon названия нет — ссылка задать названия
        self::assertSame('/marketplace/connections', $menu->filter('[data-economics-name-cabinets]')->attr('href'));
        $visible = $crawler->filter('main')->count() > 0 ? $crawler->filter('main')->text() : $crawler->filter('body')->text();
        self::assertStringNotContainsString($ozon->getId(), $visible);
        self::assertStringNotContainsString($wb->getId(), $visible);

        // выбранный кабинет без витрины за период (старая ссылка) — тоже подписью, не id
        $crawler = $client->request('GET', self::URL, ['from' => '2026-10-01', 'to' => '2026-10-05', 'connection' => $wb->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame(['Кабинет: WB Казань'], $crawler->filter('[data-economics-applied] .vf-chip')->each(static fn ($c): string => trim($c->text())));

        // после запросов ядро пересобрано: сущность — из текущего EntityManager
        $this->em()->find(MarketplaceConnection::class, $ozon->getId())?->rename('Ozon Москва');
        $this->em()->flush();
        $crawler = $client->request('GET', self::URL, ['from' => '2026-11-10', 'to' => '2026-11-18']);
        self::assertCount(0, $crawler->filter('[data-economics-name-cabinets]'), 'все кабинеты названы');
    }

    public function testFilterBarShowsTagsWithoutModeAndKeepsSkuOnlyParams(): void
    {
        $client = static::createClient();
        [$owner] = $this->seed();
        $tag = MarketplaceListingTagBuilder::aTag()->forCompanyId(self::COMPANY_ID)->build();
        $this->em()->persist($tag);
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $this->day('2026-11-10');
        // category[] и tags_mode приходят с вкладки «По SKU (NEW)»: «Динамика» их не применяет и не показывает, но и не теряет.
        $params = ['from' => '2026-11-10', 'to' => '2026-11-18', 'tags' => [(string) $tag->getId()], 'tags_mode' => 'all', 'category' => ['none'], 'q' => 'SKU'];
        $crawler = $client->request('GET', self::URL, $params);

        self::assertResponseIsSuccessful();
        $tags = $crawler->filter('[data-economics-filter="tags"]');
        self::assertCount(1, $tags->filter('.vf-ops-pill.active'));
        self::assertCount(1, $tags->filter('input[type="checkbox"][name="tags[]"][checked]'));
        self::assertCount(0, $tags->filter('input[type="radio"][name="tags_mode"]'));
        self::assertCount(1, $tags->filter('input[type="hidden"][name="tags_mode"][value="all"]'));
        self::assertSelectorNotExists('[data-economics-filter="category"]');
        self::assertSelectorNotExists('.vf-seg[aria-label="Группировка"]');
        $chips = $crawler->filter('[data-economics-applied] .vf-chip')->each(static fn ($c): string => trim($c->text()));
        self::assertCount(2, $chips);
        self::assertSame('Поиск: SKU', $chips[0]);
        self::assertStringStartsWith('Теги: ', $chips[1]);
        parse_str((string) parse_url((string) $crawler->filter('[data-economics-applied] a:contains("Сбросить всё")')->attr('href'), \PHP_URL_QUERY), $reset);
        self::assertEquals(array_diff_key($params, ['q' => true, 'tags' => true]), $reset);
    }

    /**
     * Отчёт R1 «По SKU (NEW)» — с API острова.
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function skuReport(KernelBrowser $client, array $query): array
    {
        $client->request('GET', '/api/marketplace-economics/sku', $query);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** @return array{0: User, 1: string} */
    private function seed(): array
    {
        $owner = UserBuilder::aUser()->withEmail('me-dyn@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $listing = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('SKU-992')->withName('Юбка')->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->persist($listing);
        $em->flush();

        return [$owner, (string) $listing->getId()];
    }

    private function line(string $date, ?string $listingId, string $measure, string $level, int $amount, ?int $qty = null, string $channel = 'ozon', string $connection = 'cabinet-1'): void
    {
        static::getContainer()->get(Connection::class)->insert('me_day_line', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY_ID, 'channel' => $channel, 'connection_ref' => $connection,
            'operation_date' => $date, 'listing_id' => $listingId, 'measure' => $measure, 'level' => $level, 'amount_minor' => $amount, 'quantity' => $qty,
        ]);
    }

    private function day(string $date, string $connection = 'cabinet-1', string $channel = 'ozon'): void
    {
        static::getContainer()->get(Connection::class)->insert('me_day', [
            'company_id' => self::COMPANY_ID, 'channel' => $channel, 'connection_ref' => $connection, 'operation_date' => $date, 'rules_version' => 'economics-2',
            'canon_minor' => 0, 'unallocated_minor' => 0, 'cost_price_minor' => 0, 'without_cost_price' => 0, 'line_count' => 0, 'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00',
        ]);
    }
}
