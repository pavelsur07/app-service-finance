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

final class SalesPlanReportApiTest extends WebTestCaseBase
{
    private const COMPANY_ID = '11111111-1111-1111-1111-000000005201';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000005202';
    private const L_OZON = '33333333-3333-7333-8333-000000005201';
    private const L_WB = '33333333-3333-7333-8333-000000005202';
    private const URL = '/api/marketplace-sales-plan/report';
    private const JANUARY = ['from' => '2025-01-01', 'to' => '2025-01-31'];

    public function testEmptyPeriodKeepsEveryDay(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $report = $this->get($client, []);
        self::assertSame((new \DateTimeImmutable('first day of this month'))->format('Y-m-d'), $report['from'], 'по умолчанию — текущий месяц');
        self::assertSame(['day', 'dynamics'], [$report['step'], $report['view']]);

        $report = $this->get($client, ['from' => '2024-03-01', 'to' => '2024-03-31']);
        self::assertSame([0, 0, null], [$report['total']['plan']['qty'], $report['total']['fact']['qty'], $report['total']['qty_completion']]);
        self::assertCount(31, $report['rows']);
    }

    public function testPlanAndFactOfOwnCompanyOnly(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $total = $this->get($client, self::JANUARY)['total'];
        self::assertSame([4, 3, -1, '75.0'], [$total['plan']['qty'], $total['fact']['qty'], $total['qty_deviation'], $total['qty_completion']], 'продажи другой компании не видны');
        self::assertSame(['4000.00', '3000.00', '-1000.00', '1000.00'], [$total['plan']['amount'], $total['fact']['amount'], $total['amount_deviation'], $total['fact']['average_check']]);
        self::assertSame([4, 1, 0], [$total['ordered_qty'], $total['in_transit_qty'], $total['cancelled_qty']]);
    }

    public function testBothViewsAndThreeSteps(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        foreach (['dynamics', 'listings'] as $view) {
            foreach (['day', 'week', 'month'] as $step) {
                $report = $this->get($client, self::JANUARY + ['view' => $view, 'step' => $step, 'sort' => 'fact_qty']);
                self::assertSame(3, $report['total']['fact']['qty'], sprintf('%s / %s', $view, $step));
            }
        }
        self::assertSame([self::L_OZON], array_column($report['rows'], 'listing_id'));
        self::assertCount(5, $this->get($client, self::JANUARY + ['step' => 'week'])['rows'], 'ISO-недели января 2025: 1–5, 6–12, 13–19, 20–26, 27–31');
    }

    public function testListingsArePagedAndDynamicsIsNot(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::L_WB, 'wildberries', 1);

        $second = $this->get($client, self::JANUARY + ['view' => 'listings', 'limit' => 1, 'page' => 2]);
        self::assertSame([2, 2, 1, [self::L_WB]], [$second['total_rows'], $second['page'], $second['limit'], array_column($second['rows'], 'listing_id')]);
        self::assertSame(5, $second['total']['plan']['qty'], 'итог — по всему отбору, не по странице');
        self::assertCount(31, $this->get($client, self::JANUARY + ['limit' => 1])['rows']);

        foreach ([['page' => 3, 'limit' => 1, 'code' => 'page_out_of_range'], ['page' => 0, 'code' => 'validation_failed'], ['limit' => 201, 'code' => 'validation_failed']] as $case) {
            $code = $case['code'];
            unset($case['code']);
            $client->request('GET', self::URL, self::JANUARY + ['view' => 'listings'] + $case);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($code, $this->json($client)['error']['code']);
        }
    }

    public function testMaturingDayIsMarkedAndClosedIsNot(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $closed = $this->get($client, self::JANUARY)['rows'][14];
        self::assertSame(['2025-01-15', false, false, '75.0'], [$closed['from'], $closed['maturing'], $closed['fact_incomplete'], $closed['cell']['qty_completion']]);

        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $report = $this->get($client, ['from' => $today, 'to' => $today]);
        self::assertTrue($report['rows'][0]['maturing']);
        self::assertSame(1, $report['maturing_days']);
    }

    public function testFactCoverageIsReported(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $since = array_column($this->get($client, self::JANUARY)['fact_since'], 'since', 'channel');
        ksort($since);
        self::assertSame(['ozon' => '2025-01-15', 'wildberries' => '2025-01-10'], $since);
    }

    public function testSkuFilterNarrowsReportAndOffersOwnSkusOnly(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        self::assertSame(['ozon:5201', 'wildberries:5202'], $this->skus($client, self::JANUARY), 'в списке — SKU своей компании');

        $total = $this->get($client, self::JANUARY + ['skus' => ['wildberries:5202']])['total'];
        self::assertSame([0, 0], [$total['plan']['qty'], $total['fact']['qty']], 'план и факт Ozon не попадают');
        $total = $this->get($client, self::JANUARY + ['skus' => ['ozon:5201']])['total'];
        self::assertSame([4, 3], [$total['plan']['qty'], $total['fact']['qty']]);

        self::assertSame(['ozon:404', 'ozon:5201'], $this->skus($client, self::JANUARY + ['channel' => 'ozon', 'skus' => ['ozon:404']]), 'варианты — маркетплейса фильтра; выбранный SKU без листинга остаётся');
        self::assertSame(4, $this->get($client, self::JANUARY + ['skus' => ['yandex:1', 'ozon:', '5201']])['total']['plan']['qty'], 'мусор в фильтре отбрасывается');
    }

    public function testInvalidFilterAndChangedCompanyAreRejected(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        foreach (['', '/export', '/skus'] as $path) {
            $client->request('GET', self::URL.$path, ['from' => '2026-02-30']);
            self::assertResponseStatusCodeSame(422, $path);
            self::assertSame(['code' => 'invalid_sales_plan', 'message' => 'Дата — в виде ГГГГ-ММ-ДД.'], $this->json($client)['error']);

            $client->request('GET', self::URL.$path, ['company' => self::OTHER_COMPANY_ID]);
            self::assertResponseStatusCodeSame(409, $path);
            self::assertSame('company_changed', $this->json($client)['error']['code']);
        }
    }

    public function testXlsxRepeatsTheView(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $client->request('GET', self::URL.'/export', self::JANUARY + ['view' => 'listings', 'company' => self::COMPANY_ID]);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        self::assertStringContainsString('rnp_2025-01-01_2025-01-31.xlsx', (string) $client->getResponse()->headers->get('Content-Disposition'));
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function get(KernelBrowser $client, array $query): array
    {
        $client->request('GET', self::URL, $query);
        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string>
     */
    private function skus(KernelBrowser $client, array $query): array
    {
        $client->request('GET', self::URL.'/skus', $query);
        self::assertResponseIsSuccessful();
        $values = array_column($this->json($client)['items'], 'value');
        sort($values);

        return $values;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function planDay(string $listingId, string $channel, int $qty): void
    {
        $this->em()->getConnection()->executeStatement(
            'INSERT INTO msp_plan_day (id, company_id, listing_id, channel, plan_date, sales_qty, sales_amount_minor, cost_amount_minor, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            [Uuid::uuid7()->toString(), self::COMPANY_ID, $listingId, $channel, '2025-01-15', $qty, $qty * 1_000_00, 0],
        );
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
        $this->planDay(self::L_OZON, 'ozon', 4);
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
