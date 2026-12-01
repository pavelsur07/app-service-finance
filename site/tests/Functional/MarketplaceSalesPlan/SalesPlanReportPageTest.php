<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceSalesPlan;

use App\Company\Entity\User;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

final class SalesPlanReportPageTest extends WebTestCaseBase
{
    private const COMPANY_ID = '11111111-1111-1111-1111-000000005201';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000005202';
    private const L_OZON = '33333333-3333-3333-3333-000000005201';
    private const L_WB = '33333333-3333-3333-3333-000000005202';
    private const URL = '/marketplace/sales-plan';
    private const JANUARY = ['from' => '2025-01-01', 'to' => '2025-01-31'];

    public function testPageOpensWithoutPlanAndFact(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $crawler = $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-fact-total]'));

        $crawler = $client->request('GET', self::URL, ['from' => '2024-03-01', 'to' => '2024-03-31']);
        self::assertResponseIsSuccessful();
        self::assertSame(['0', '0'], [$this->total($crawler, 'plan-qty'), $this->total($crawler, 'fact-qty')]);
        self::assertCount(31, $crawler->filter('tr[data-fact-row]'));
    }

    public function testPlanAndFactOfOwnCompanyOnly(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $crawler = $client->request('GET', self::URL, self::JANUARY);
        self::assertResponseIsSuccessful();
        self::assertSame(['4', '3', '−1', '75,0'], [$this->total($crawler, 'plan-qty'), $this->total($crawler, 'fact-qty'), $this->total($crawler, 'qty-dev'), $this->total($crawler, 'qty-pct')], 'продажи другой компании не видны');
        self::assertSame(['4', '1', '0'], [$this->total($crawler, 'ordered'), $this->total($crawler, 'in-transit'), $this->total($crawler, 'cancelled')]);
        self::assertSame(['Продажи, шт', 'Продажи, ₽', 'Ср. чек, ₽', 'ВП, ₽', 'Ozon, шт'], $crawler->filter('thead th.me-col-group')->each(static fn ($th): string => trim($th->text())), 'шапка в два уровня, как «Экономика SKU»');
        self::assertSame('План', trim($crawler->filter('thead th[data-column="plan-qty"]')->text()));
        self::assertSame('Продажи по плану, шт', $crawler->filter('thead th[data-column="plan-qty"]')->attr('title'));
        self::assertCount(16, $crawler->filter('thead th[data-column]'), 'у каждой колонки — короткая подпись и полное название');
    }

    public function testBothViewsAndThreeStepsOpen(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        foreach (['dynamics', 'listings'] as $view) {
            foreach (['day', 'week', 'month'] as $step) {
                $crawler = $client->request('GET', self::URL, self::JANUARY + ['view' => $view, 'step' => $step, 'sort' => 'fact_qty']);
                self::assertResponseIsSuccessful(sprintf('%s / %s', $view, $step));
                self::assertSame('3', $this->total($crawler, 'fact-qty'));
            }
        }
        self::assertCount(1, $crawler->filter(sprintf('tr[data-fact-row="%s"]', self::L_OZON)));
        self::assertCount(5, $client->request('GET', self::URL, self::JANUARY + ['step' => 'week'])->filter('tr[data-fact-row]'), 'ISO-недели января 2025: 1–5, 6–12, 13–19, 20–26, 27–31');
    }

    public function testMaturingDayIsMarkedAndClosedIsNot(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $closed = $client->request('GET', self::URL, self::JANUARY)->filter('tr[data-fact-row="2025-01-15"]');
        self::assertCount(0, $closed->filter('[data-maturing]'));
        self::assertCount(1, $closed->filter('[data-col="qty-pct"].text-danger'), 'закрытый день ниже 90 % — провал');

        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $crawler = $client->request('GET', self::URL, ['from' => $today, 'to' => $today]);
        self::assertCount(1, $crawler->filter(sprintf('tr[data-fact-row="%s"] [data-maturing]', $today)));
        self::assertCount(0, $crawler->filter('.text-danger[data-col]'), 'дозревающий день без цвета провала');
    }

    public function testPeriodBeforeFactCoverageIsExplained(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $crawler = $client->request('GET', self::URL, self::JANUARY);
        self::assertStringContainsString('Факт Wildberries есть с 10.01.2025', $crawler->filter('[data-fact-since]')->text());
        self::assertStringContainsString('Факт Ozon есть с 15.01.2025', $crawler->filter('[data-fact-since]')->text());
    }

    public function testSkuFilterNarrowsReportAndOffersOwnSkusOnly(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $crawler = $client->request('GET', self::URL, self::JANUARY);
        $options = $crawler->filter('[data-sku-filter] input[name="skus[]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value'));
        sort($options);
        self::assertSame(['ozon:5201', 'wildberries:5202'], $options, 'в списке — SKU своей компании');
        self::assertSame('Все SKU', trim($crawler->filter('[data-sku-filter] button')->text()));

        $crawler = $client->request('GET', self::URL, self::JANUARY + ['skus' => ['wildberries:5202']]);
        self::assertResponseIsSuccessful();
        self::assertSame(['0', '0'], [$this->total($crawler, 'plan-qty'), $this->total($crawler, 'fact-qty')], 'план и факт Ozon не попадают');
        self::assertSame('Выбрано: 1', trim($crawler->filter('[data-sku-filter] button')->text()));
        self::assertCount(1, $crawler->filter('[data-sku-filter] input[value="wildberries:5202"][checked]'));
        self::assertStringContainsString('skus%5B0%5D=wildberries:5202', (string) $crawler->filter('a[href*="format=xlsx"]')->attr('href'), 'xlsx — та же выборка');

        $crawler = $client->request('GET', self::URL, self::JANUARY + ['skus' => ['ozon:5201']]);
        self::assertSame(['4', '3'], [$this->total($crawler, 'plan-qty'), $this->total($crawler, 'fact-qty')]);

        $crawler = $client->request('GET', self::URL, self::JANUARY + ['view' => 'listings', 'channel' => 'ozon', 'skus' => ['ozon:404']]);
        $options = $crawler->filter('[data-sku-filter] input[name="skus[]"]')->each(static fn (Crawler $input): string => (string) $input->attr('value'));
        self::assertSame(['ozon:404', 'ozon:5201'], $options, 'варианты — маркетплейса фильтра; выбранный SKU без листинга остаётся');
        self::assertCount(1, $crawler->filter('[data-sku-filter] input[value="ozon:404"][checked]'));
        self::assertStringContainsString('skus%5B0%5D=ozon:404', (string) $crawler->filter('thead th[data-column="fact-qty"] a')->attr('href'), 'сортировка сохраняет выбор');

        $crawler = $client->request('GET', self::URL, self::JANUARY + ['skus' => ['yandex:1', 'ozon:', '5201']]);
        self::assertResponseIsSuccessful('мусор в фильтре отбрасывается');
        self::assertSame('4', $this->total($crawler, 'plan-qty'));
    }

    public function testInvalidFilterShowsMessage(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $crawler = $client->request('GET', self::URL, ['from' => '2026-02-30']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Дата — в виде ГГГГ-ММ-ДД.', $crawler->filter('.alert-danger')->text());
    }

    public function testXlsxRepeatsTheView(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $client->request('GET', self::URL, self::JANUARY + ['view' => 'listings', 'format' => 'xlsx']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        self::assertStringContainsString('rnp_2025-01-01_2025-01-31.xlsx', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }

    private function total(Crawler $crawler, string $col): string
    {
        return trim(str_replace(["\u{a0}", ' %'], ['', ''], $crawler->filter(sprintf('[data-fact-total] [data-col="%s"]', $col))->text()));
    }

    private function seed(): User
    {
        $owner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000005201')->withEmail('sales-plan-report@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $otherOwner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000005202')->withEmail('sales-plan-report-2@example.test')->build();
        $other = CompanyBuilder::aCompany()->withId(self::OTHER_COMPANY_ID)->withOwner($otherOwner)->build();
        $em = $this->em();
        foreach ([$owner, $company, $otherOwner, $other] as $entity) {
            $em->persist($entity);
        }
        $em->persist(MarketplaceListingBuilder::aListing()->withId(self::L_OZON)->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('5201')->withName('Товар 5201')->build());
        $em->persist(MarketplaceListingBuilder::aListing()->withId(self::L_WB)->forCompany($company)->withMarketplace(MarketplaceType::WILDBERRIES)->withMarketplaceSku('5202')->withName('Товар 5202')->build());
        $em->flush();
        $db = $em->getConnection();
        $db->executeStatement(
            'INSERT INTO msp_plan_day (id, company_id, listing_id, channel, plan_date, sales_qty, sales_amount_minor, cost_amount_minor, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [Uuid::uuid7()->toString(), self::COMPANY_ID, self::L_OZON, 'ozon', '2025-01-15', 4, 4_000_00, 0],
        );
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        foreach ([
            [self::COMPANY_ID, 'ozon', 'P-1', 'oz-1', 'fbo', '2025-01-15', '5201', '', 3, 3_000_00, 'delivered'],
            [self::COMPANY_ID, 'ozon', 'P-2', 'oz-1', 'fbo', '2025-01-15', '5201', '', 1, 1_000_00, 'ordered'],
            [self::OTHER_COMPANY_ID, 'ozon', 'P-9', 'oz-9', 'fbo', '2025-01-15', '5201', '', 50, 50_000_00, 'delivered'],
            [self::COMPANY_ID, 'wildberries', 'S-1', 'wb-1', 'sales', $today, '5202', 'UNKNOWN', 1, 100_00, 'delivered'],
        ] as [$companyId, $channel, $ref, $cabinet, $source, $date, $sku, $size, $qty, $amount, $status]) {
            $db->executeStatement(
                'INSERT INTO mord_line (company_id, channel, order_ref, line_key, connection_ref, source, period_date, order_date, marketplace_sku, size, quantity, amount_minor, status, raw_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$companyId, $channel, $ref, $sku, $cabinet, $source, $date, $date, $sku, $size, $qty, $amount, $status, $status],
            );
        }
        foreach ([['ozon', 'oz-1', 'fbo', '2025-01-15'], ['wildberries', 'wb-1', 'sales', '2025-01-10']] as [$channel, $cabinet, $source, $date]) {
            $db->executeStatement(
                'INSERT INTO mord_day (company_id, channel, connection_ref, source, period_date, facts_revision, rules_version, row_count, control_qty, control_amount_minor, translated_at) VALUES (?, ?, ?, ?, ?, 1, ?, 0, 0, 0, NOW())',
                [self::COMPANY_ID, $channel, $cabinet, $source, $date, '1'],
            );
        }
        $em->clear();

        return $owner;
    }

    private function login(KernelBrowser $client, User $user): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
    }
}
