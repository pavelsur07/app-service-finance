<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceSalesPlan;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Marketplace\Enum\MarketplaceType;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanExportRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Infrastructure\Http\SalesPlanApiCsrfListener;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxWriter;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class SalesPlanPlanApiTest extends WebTestCaseBase
{
    use ClockSensitiveTrait;

    private const COMPANY_ID = '11111111-1111-1111-1111-000000004101';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000004102';
    private const L_OZON = '33333333-3333-7333-8333-000000004101';
    private const L_WB = '33333333-3333-7333-8333-000000004102';
    private const FOREIGN = '33333333-3333-7333-8333-000000004109';
    private const URL = '/api/marketplace-sales-plan/plan';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testMonthTotalsOfOwnCompanyAndListingsWithoutPlan(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2027-01-01', 50, 5_000_000, 0);
        $this->planDay(self::OTHER_COMPANY_ID, self::FOREIGN, '2026-12-01', 7, 700_000, 0);

        $plan = $this->get($client, '', ['month' => '2026-12']);
        self::assertSame(['2026-12', 'декабрь 2026', 2], [$plan['month'], $plan['month_label'], $plan['total_rows']]);
        self::assertSame([self::L_OZON, self::L_WB], array_column($plan['rows'], 'listing_id'), 'с планом — первым, без плана тоже в таблице, чужих нет');
        self::assertSame(['qty' => 5, 'amount' => '5000.00', 'average_check' => '1000.00', 'unit_cost' => '400.00', 'gross_profit' => '3000.00'], $plan['rows'][0]['plan']);
        self::assertSame([2, 0, 5], [$plan['rows'][0]['days'], $plan['rows'][1]['days'], $plan['total']['qty']]);

        self::assertSame([self::L_WB], array_column($this->get($client, '', ['month' => '2026-12', 'channel' => 'wildberries'])['rows'], 'listing_id'));
        $second = $this->get($client, '', ['month' => '2026-12', 'limit' => 1, 'page' => 2]);
        self::assertSame([[self::L_WB], 2, 5], [array_column($second['rows'], 'listing_id'), $second['total_rows'], $second['total']['qty']]);

        foreach ([[['month' => '2026-13'], 'invalid_sales_plan'], [['page' => 9], 'page_out_of_range'], [['limit' => 201], 'validation_failed']] as [$query, $code]) {
            $client->request('GET', self::URL, $query);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($code, $this->json($client)['error']['code']);
        }
        foreach (['', '/export', '/listings/'.self::L_OZON] as $path) {
            $client->request('GET', self::URL.$path, ['company' => self::OTHER_COMPANY_ID]);
            self::assertResponseStatusCodeSame(409, $path);
        }
    }

    public function testFillSelectedListingsAndAllByFilter(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $result = $this->post($client, '/fill', ['month' => '2026-12', 'listing_ids' => [self::L_OZON], 'qty' => '31', 'check' => '1 000,50', 'cost' => '']);
        self::assertSame(['month_label' => 'декабрь 2026', 'listings' => 1, 'cells' => 31], $result);
        self::assertSame([31, 3_101_550], $this->planSums(self::L_OZON));

        $this->post($client, '/fill', ['month' => '2026-12', 'channel' => 'wildberries', 'all' => true, 'qty' => '10', 'check' => '500', 'cost' => '100']);
        self::assertSame([10, 500_000], $this->planSums(self::L_WB));
        self::assertSame([31, 3_101_550], $this->planSums(self::L_OZON), '«все по фильтру» не трогает другой маркетплейс');
    }

    public function testFillOfChangedCompanyIsRejected(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $body = ['month' => '2026-12', 'all' => true, 'qty' => '10', 'check' => '500', 'cost' => '100'];

        $error = $this->post($client, '/fill', $body + ['company' => self::OTHER_COMPANY_ID], 409)['error'];
        self::assertSame('company_changed', $error['code']);
        self::assertSame([0, 0], $this->planSums(self::L_OZON), 'страница открыта для другой компании — ничего не записано');

        $this->post($client, '/fill', $body + ['company' => self::COMPANY_ID]);
        self::assertSame([10, 500_000], $this->planSums(self::L_OZON));
    }

    public function testFillWithForeignListingOrBadInputWritesNothing(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $valid = ['month' => '2026-12', 'listing_ids' => [self::L_OZON], 'qty' => '31', 'check' => '100', 'cost' => '0'];

        foreach ([
            [['listing_ids' => [self::L_OZON, self::FOREIGN]], 'План не записан'],
            [['listing_ids' => []], 'Отметьте листинги'],
            [['listing_ids' => [], 'all' => true, 'q' => 'нет такого'], 'не попал ни один'],
            [['qty' => '2,5'], 'целое число'],
            [['check' => 'x'], 'Средний чек'],
            [['cost' => '1,234'], 'Себестоимость'],
            [['month' => '2026-13'], 'Месяц'],
        ] as [$change, $message]) {
            self::assertStringContainsString($message, $this->post($client, '/fill', $change + $valid, 422)['error']['message']);
        }
        self::assertSame([0, 0], $this->planSums(self::L_OZON));
        self::assertSame([0, 0], $this->planSums(self::FOREIGN, self::OTHER_COMPANY_ID));
    }

    public function testListingPanelOfOwnListingOnly(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);

        $panel = $this->get($client, '/listings/'.self::L_OZON, ['month' => '2026-12']);
        self::assertSame([5, '1000.00', '400.00'], [$panel['row']['plan']['qty'], $panel['row']['plan']['average_check'], $panel['row']['plan']['unit_cost']]);
        self::assertCount(31, $panel['days']);
        self::assertSame(['2026-12-01', 3, '3000.00'], [$panel['days'][0]['from'], $panel['days'][0]['cell']['plan']['qty'], $panel['days'][0]['cell']['plan']['amount']]);
        self::assertSame(0, $panel['days'][2]['cell']['plan']['qty']);

        foreach (['', '/base'] as $path) {
            foreach ([self::FOREIGN, '018f0000-0000-7000-8000-000000000001'] as $id) {
                $client->request('GET', self::URL.'/listings/'.$id.$path, ['month' => '2026-12', 'base' => '2026-11']);
                self::assertResponseStatusCodeSame(404);
                self::assertSame('listing_not_found', $this->json($client)['error']['code']);
            }
        }
    }

    public function testArchivedListingHasPanelOnlyWithPlan(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->em()->getConnection()->executeStatement('UPDATE marketplace_listings SET is_active = false WHERE id = ?', [self::L_OZON]);

        $client->request('GET', self::URL.'/listings/'.self::L_OZON, ['month' => '2026-12']);
        self::assertResponseStatusCodeSame(404);

        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 0);
        self::assertFalse($this->get($client, '/listings/'.self::L_OZON, ['month' => '2026-12'])['row']['is_active']);
    }

    public function testSaveDaysChangesOnlyThatListingMonthAndRepeatChangesNothing(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-06', 1, 100_000, 40_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2027-01-01', 9, 900_000, 0);
        $this->planDay(self::COMPANY_ID, self::L_WB, '2026-12-01', 5, 500_000, 0);
        $body = self::days(['2026-12-01' => ['4', '3'], '2026-12-02' => ['0', '2'], '2026-12-05' => ['1', ''], '2026-12-06' => ['', '1'], '2027-01-01' => ['0', '9']])
            + ['check' => '1 000,50', 'cost' => '400', 'was_check' => '1000.00', 'was_cost' => '400.00'];

        self::assertSame(['created' => 1, 'changed' => 1, 'deleted' => 2], $this->post($client, '/listings/'.self::L_OZON.'/days', $body));
        self::assertSame([['2026-12-01', 4, 400_200, 160_000], ['2026-12-05', 1, 100_050, 40_000], ['2027-01-01', 9, 900_000, 0]], $this->planDays(self::L_OZON), '0 и пусто — день убран; новый чек — на все дни; другой месяц не тронут');
        self::assertSame([5, 500_000], $this->planSums(self::L_WB));

        self::assertSame(['created' => 0, 'changed' => 0, 'deleted' => 0], $this->post($client, '/listings/'.self::L_OZON.'/days', $body), 'повтор (двойной клик) ничего не меняет');
    }

    public function testSaveDaysWithSamePricesTouchesOnlyChangedDaysAndKeepsConcurrentEdits(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 1, 10_000, 0);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 20_002, 0);
        $prices = ['check' => '100.01', 'cost' => '0.00', 'was_check' => '100.01', 'was_cost' => '0.00'];

        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-07', 3, 30_000, 0); // кто-то другой, пока панель открыта
        $this->post($client, '/listings/'.self::L_OZON.'/days', $prices + self::days(['2026-12-01' => ['1', '1'], '2026-12-02' => ['2', '2'], '2026-12-03' => ['1', ''], '2026-12-07' => ['', '']]));
        self::assertSame([['2026-12-01', 1, 10_000, 0], ['2026-12-02', 2, 20_002, 0], ['2026-12-03', 1, 10_001, 0], ['2026-12-07', 3, 30_000, 0]], $this->planDays(self::L_OZON), 'чек дней не выравнивается средним; чужая правка 07.12 цела');

        $error = $this->post($client, '/listings/'.self::L_OZON.'/days', $prices + self::days(['2026-12-07' => ['5', '']]), 409)['error'];
        self::assertSame('plan_changed', $error['code']);
        self::assertStringContainsString('день 07.12', $error['message']);
        self::assertSame(3, $this->planDays(self::L_OZON)[3][1], 'день, изменённый другим, не перезаписан');
    }

    public function testSaveDaysWithBadInputOrForeignListingWritesNothing(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);

        foreach ([
            [self::L_OZON, ['2026-12-01' => ['4', '3'], '2026-12-02' => ['x', '']], ['check' => '1000'], '02.12 — Продажи'],
            [self::L_OZON, ['2026-12-01' => ['4', '3']], ['check' => ''], 'средний чек'],
            [self::L_OZON, ['2026-12-01' => ['4', '3']], ['check' => '1000', 'qty' => '6', 'was_qty' => '3'], '«Разложить по дням»'],
            [self::FOREIGN, ['2026-12-01' => ['4', '']], ['check' => '1000'], 'не найден'],
        ] as [$listingId, $days, $fields, $message]) {
            self::assertStringContainsStringIgnoringCase($message, $this->post($client, '/listings/'.$listingId.'/days', $fields + self::days($days) + ['cost' => '0'], 422)['error']['message']);
        }
        $error = $this->post($client, '/listings/'.self::L_OZON.'/days', ['month' => '2026-12', 'days' => [['date' => '2026-12-01', 'qty' => 4]]], 422)['error'];
        self::assertSame('validation_failed', $error['code']);
        self::assertSame([['2026-12-01', 3, 300_000, 120_000]], $this->planDays(self::L_OZON));
        self::assertSame([0, 0], $this->planSums(self::FOREIGN, self::OTHER_COMPANY_ID));
    }

    public function testExportUploadPreviewAndApply(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);

        $client->request('GET', self::URL.'/export', ['month' => '2026-12']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('sales-plan_2026-12.xlsx', (string) $client->getResponse()->headers->get('Content-Disposition'));
        $exported = $this->readXlsx((string) $client->getInternalResponse()->getContent());
        self::assertCount(62, $exported, 'два листинга × 31 день');
        $planned = current(array_filter($exported, static fn (SalesPlanFileRow $row): bool => self::L_OZON === $row->listingId && '2026-12-02' === $row->date));
        self::assertInstanceOf(SalesPlanFileRow::class, $planned);
        self::assertSame(['2', '1000', '400'], [$planned->qty, $planned->check, $planned->unitCost]);

        $preview = $this->upload($client, $this->planFile([
            new SalesPlanExportRow(self::L_OZON, 'ozon', null, 'SKU-4101', '', null, '2026-12-01', 4, 150_000, 50_000),
            new SalesPlanExportRow(self::L_OZON, 'ozon', null, 'SKU-4101', '', null, '2026-12-02', 0, null, null),
            new SalesPlanExportRow(self::FOREIGN, 'ozon', null, 'FOREIGN-SKU', '', null, '2026-12-01', 1, 100, 0),
        ]));
        self::assertResponseIsSuccessful();
        self::assertSame(['created' => 1, 'changed' => 0, 'deleted' => 1], $preview['counts']);
        self::assertSame([3, 2, 1], [$preview['rows_count'], $preview['changes_total'], $preview['errors_total']], 'чужой листинг — строка с ошибкой');
        self::assertSame(['new', null, 4, '6000.00', '2000.00'], [$preview['changes'][0]['kind'], $preview['changes'][0]['old_qty'], $preview['changes'][0]['qty'], $preview['changes'][0]['amount'], $preview['changes'][0]['cost']]);
        self::assertSame([2, 200_000], $this->planSums(self::L_OZON), 'предпросмотр ничего не пишет');

        $apply = ['rows' => $preview['rows'], 'fingerprint' => $preview['fingerprint']];
        self::assertSame(['created' => 1, 'changed' => 0, 'deleted' => 1], $this->post($client, '/import/apply', $apply));
        self::assertSame([4, 600_000], $this->planSums(self::L_OZON));
        self::assertSame([0, 0], $this->planSums(self::FOREIGN, self::OTHER_COMPANY_ID));
        self::assertSame(['created' => 0, 'changed' => 0, 'deleted' => 0], $this->post($client, '/import/apply', $apply), 'повтор ничего не меняет');
    }

    public function testApplyAfterPlanChangedOrBrokenRowsIsRejected(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $preview = $this->upload($client, $this->planFile([new SalesPlanExportRow(self::L_OZON, 'ozon', null, 'SKU-4101', '', null, '2026-12-01', 4, 150_000, 0)]));
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 9, 900_000, 0);

        $error = $this->post($client, '/import/apply', ['rows' => $preview['rows'], 'fingerprint' => $preview['fingerprint']], 409)['error'];
        self::assertSame('plan_changed', $error['code']);
        self::assertStringContainsString('План изменился', $error['message']);
        foreach (['{', '[[1,"a"]]', '{"a":1}'] as $rows) {
            self::assertSame('invalid_sales_plan', $this->post($client, '/import/apply', ['rows' => $rows, 'fingerprint' => 'x'], 422)['error']['code']);
        }
        self::assertSame([9, 900_000], $this->planSums(self::L_OZON));
    }

    public function testUploadRejectsMissingAndForeignFormat(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $client->request('POST', self::URL.'/import', server: $this->headers($client));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Файл не загружен.', $this->json($client)['error']['message']);

        $file = $this->files[] = sys_get_temp_dir().'/msp-'.bin2hex(random_bytes(4)).'.csv';
        file_put_contents($file, 'a;b');
        self::assertStringContainsString('Нужен файл xlsx', $this->upload($client, $file)['error']['message']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testBaseMonthSuggestsFactAndWritesNothing(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-15 12:00', new \DateTimeZone('Europe/Moscow')));
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->seedFacts();
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);

        $bases = $this->get($client, '/listings/'.self::L_OZON, ['month' => '2026-12'])['bases'];
        self::assertCount(12, $bases);
        self::assertSame([['month' => '2026-11', 'label' => 'ноябрь 2026'], '2025-12'], [$bases[0], $bases[11]['month']], '12 месяцев до месяца плана, новые первыми');
        self::assertSame('2026-11', $this->get($client, '/listings/'.self::L_OZON, ['month' => '2027-02'])['bases'][0]['month'], 'не позже прошлого месяца');

        self::assertSame(
            ['month' => '2026-11', 'label' => 'ноябрь 2026', 'qty' => 6, 'check' => '1000.50', 'unit_cost' => '400.00', 'maturing' => true, 'incomplete' => false],
            $this->base($client, '2026-11'),
            'выкуплено за ноябрь: заказанные без выкупа и чужая компания не в счёт; цена — на 01.12',
        );
        $october = $this->base($client, '2026-10');
        self::assertSame([2, '900.00', false, false], [$october['qty'], $october['check'], $october['maturing'], $october['incomplete']], 'октябрь закрыт и полон');
        $september = $this->base($client, '2026-09');
        self::assertSame([0, null, true], [$september['qty'], $september['check'], $september['incomplete']], 'факт Ozon начинается с 01.10');

        $client->request('GET', self::URL.'/listings/'.self::L_OZON.'/base', ['month' => '2026-12', 'base' => '2026-11', 'company' => self::OTHER_COMPANY_ID]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('company_changed', $this->json($client)['error']['code']);

        foreach (['2026-12', '2027-01', '2025-11', 'abc', ''] as $base) {
            $client->request('GET', self::URL.'/listings/'.self::L_OZON.'/base', ['month' => '2026-12', 'base' => $base]);
            self::assertResponseStatusCodeSame(422, $base);
        }
        self::assertSame([3, 300_000], $this->planSums(self::L_OZON), 'подстановка ничего не пишет');
    }

    public function testReadOnlyMemberCanViewAndExportButNotWrite(): void
    {
        $client = static::createClient();
        $this->seed();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Только чтение маркетплейсов', [Module::MARKETPLACE->value => AccessLevel::READ->value]);
        $reader = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('sales-plan-reader@example.test')->withRoles(['ROLE_COMPANY_USER'])->build();
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole($role)->build();
        foreach ([$role, $reader, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($client, $reader);

        $this->get($client, '', []);
        $this->get($client, '/listings/'.self::L_OZON, ['month' => '2026-12']);
        $client->request('GET', self::URL.'/export');
        self::assertResponseIsSuccessful();

        $headers = $this->headers($client);
        foreach (self::writePaths() as $path) {
            $client->jsonRequest('POST', self::URL.$path, [], $headers);
            self::assertResponseStatusCodeSame(403, $path);
            self::assertStringNotContainsString('invalid_csrf', (string) $client->getResponse()->getContent(), 'отказ — по праву, а не по токену');
        }
    }

    public function testWritesRequireCsrfToken(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        foreach (self::writePaths() as $path) {
            $client->jsonRequest('POST', self::URL.$path, [], ['HTTP_X_CSRF_TOKEN' => 'bad']);
            self::assertResponseStatusCodeSame(403, $path);
            self::assertSame('invalid_csrf', $this->json($client)['error']['code']);
        }
    }

    /**
     * @return list<string>
     */
    private static function writePaths(): array
    {
        return ['/fill', '/listings/'.self::L_OZON.'/days', '/import', '/import/apply'];
    }

    /**
     * @param array<string, array{string, string}> $days дата → [введено, показано]
     *
     * @return array{month: string, days: list<array{date: string, qty: string, was: string}>}
     */
    private static function days(array $days): array
    {
        $rows = [];
        foreach ($days as $date => [$qty, $was]) {
            $rows[] = ['date' => $date, 'qty' => $qty, 'was' => $was];
        }

        return ['month' => '2026-12', 'days' => $rows];
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function get(KernelBrowser $client, string $path, array $query): array
    {
        $client->request('GET', self::URL.$path, $query);
        self::assertResponseIsSuccessful();

        return $this->json($client);
    }

    /**
     * @return array<string, mixed>
     */
    private function base(KernelBrowser $client, string $base): array
    {
        return $this->get($client, '/listings/'.self::L_OZON.'/base', ['month' => '2026-12', 'base' => $base]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function post(KernelBrowser $client, string $path, array $body, int $status = 200): array
    {
        $client->jsonRequest('POST', self::URL.$path, $body, $this->headers($client));
        self::assertResponseStatusCodeSame($status);

        return $this->json($client);
    }

    /**
     * @return array{HTTP_X_CSRF_TOKEN: string}
     */
    private function headers(KernelBrowser $client): array
    {
        return ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, SalesPlanApiCsrfListener::TOKEN_ID)];
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function seed(): User
    {
        $owner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000004101')->withEmail('sales-plan-page@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $otherOwner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000004102')->withEmail('sales-plan-page-2@example.test')->build();
        $other = CompanyBuilder::aCompany()->withId(self::OTHER_COMPANY_ID)->withOwner($otherOwner)->build();
        $em = $this->em();
        foreach ([$owner, $company, $otherOwner, $other] as $entity) {
            $em->persist($entity);
        }
        $listings = [
            self::L_OZON => [$company, MarketplaceType::OZON, 'SKU-4101'],
            self::L_WB => [$company, MarketplaceType::WILDBERRIES, '4102'],
            self::FOREIGN => [$other, MarketplaceType::OZON, 'FOREIGN-SKU'],
        ];
        foreach ($listings as $id => [$owning, $marketplace, $sku]) {
            $em->persist(MarketplaceListingBuilder::aListing()->withId($id)->forCompany($owning)->withMarketplace($marketplace)->withMarketplaceSku($sku)->withName('Товар '.$sku)->build());
        }
        $em->flush();
        $em->getConnection()->insert('marketplace_inventory_cost_prices', [
            'id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY_ID, 'listing_id' => self::L_WB,
            'effective_from' => '2026-01-01', 'price_amount' => '250.00', 'price_currency' => 'RUB', 'created_at' => '2026-11-30 10:00:00',
        ]);
        $em->clear();

        return $owner;
    }

    /**
     * Факт Ozon с 01.10.2026: ноябрь — 6 шт выкуплено на 6003,00 ₽ (и 5 шт заказаны без выкупа), октябрь — 2 шт по
     * 900 ₽; у чужой компании тот же SKU. Цена листинга: 350 ₽ с 01.01, 400 ₽ с 01.12.
     */
    private function seedFacts(): void
    {
        $db = $this->em()->getConnection();
        $db->executeStatement(
            'INSERT INTO mord_day (company_id, channel, connection_ref, source, period_date, facts_revision, rules_version, row_count, control_qty, control_amount_minor, translated_at) VALUES (?, ?, ?, ?, ?, 1, ?, 0, 0, 0, NOW())',
            [self::COMPANY_ID, 'ozon', 'oz-1', 'fbo', '2026-10-01', '1'],
        );
        foreach ([
            [self::COMPANY_ID, 'P-1', '2026-11-03', 4, 400_200, 'delivered'],
            [self::COMPANY_ID, 'P-2', '2026-11-20', 2, 200_100, 'delivered'],
            [self::COMPANY_ID, 'P-3', '2026-11-21', 5, 500_000, 'ordered'],
            [self::OTHER_COMPANY_ID, 'P-9', '2026-11-05', 50, 5_000_000, 'delivered'],
            [self::COMPANY_ID, 'P-4', '2026-10-10', 2, 180_000, 'delivered'],
        ] as [$companyId, $ref, $date, $qty, $amount, $status]) {
            $db->executeStatement(
                'INSERT INTO mord_line (company_id, channel, order_ref, line_key, connection_ref, source, period_date, order_date, marketplace_sku, size, quantity, amount_minor, status, raw_status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$companyId, 'ozon', $ref, 'SKU-4101', 'oz-1', 'fbo', $date, $date, 'SKU-4101', '', $qty, $amount, $status, $status],
            );
        }
        foreach (['2026-01-01' => '350.00', '2026-12-01' => '400.00'] as $from => $price) {
            $db->insert('marketplace_inventory_cost_prices', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY_ID, 'listing_id' => self::L_OZON,
                'effective_from' => $from, 'price_amount' => $price, 'price_currency' => 'RUB', 'created_at' => '2026-11-30 10:00:00',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(KernelBrowser $client, string $file): array
    {
        $client->request('POST', self::URL.'/import', files: ['file' => new UploadedFile($file, basename($file), test: true)], server: $this->headers($client));

        return $this->json($client);
    }

    private function login(KernelBrowser $client, User $user): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
    }

    /**
     * @return list<array{string, int, int, int}> дни плана листинга: дата, шт, сумма, себестоимость
     */
    private function planDays(string $listingId): array
    {
        return array_map(
            static fn (array $row): array => [(string) $row['plan_date'], (int) $row['sales_qty'], (int) $row['sales_amount_minor'], (int) $row['cost_amount_minor']],
            $this->em()->getConnection()->fetchAllAssociative(
                'SELECT plan_date, sales_qty, sales_amount_minor, cost_amount_minor FROM msp_plan_day WHERE company_id = ? AND listing_id = ? ORDER BY plan_date',
                [self::COMPANY_ID, $listingId],
            ),
        );
    }

    private function planDay(string $companyId, string $listingId, string $date, int $qty, int $amount, int $cost): void
    {
        $this->em()->getConnection()->executeStatement(
            'INSERT INTO msp_plan_day (id, company_id, listing_id, channel, plan_date, sales_qty, sales_amount_minor, cost_amount_minor, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (company_id, listing_id, plan_date) DO UPDATE SET sales_qty = EXCLUDED.sales_qty, sales_amount_minor = EXCLUDED.sales_amount_minor, cost_amount_minor = EXCLUDED.cost_amount_minor',
            [Uuid::uuid7()->toString(), $companyId, $listingId, self::L_WB === $listingId ? 'wildberries' : 'ozon', $date, $qty, $amount, $cost, '2026-11-30 10:00:00'],
        );
    }

    /**
     * @return array{int, int} шт и сумма плана листинга
     */
    private function planSums(string $listingId, string $companyId = self::COMPANY_ID): array
    {
        $row = $this->em()->getConnection()->fetchNumeric(
            'SELECT COALESCE(SUM(sales_qty), 0), COALESCE(SUM(sales_amount_minor), 0) FROM msp_plan_day WHERE company_id = ? AND listing_id = ?',
            [$companyId, $listingId],
        );

        return [(int) ($row[0] ?? 0), (int) ($row[1] ?? 0)];
    }

    /**
     * @param list<SalesPlanExportRow> $rows
     */
    private function planFile(array $rows): string
    {
        $file = $this->files[] = sys_get_temp_dir().'/msp-'.bin2hex(random_bytes(4)).'.xlsx';
        (new SalesPlanXlsxWriter())->write($rows, $file);

        return $file;
    }

    /**
     * @return list<SalesPlanFileRow>
     */
    private function readXlsx(string $content): array
    {
        $file = $this->files[] = sys_get_temp_dir().'/msp-'.bin2hex(random_bytes(4)).'.xlsx';
        file_put_contents($file, $content);

        return (new SalesPlanXlsxReader())->read($file);
    }
}
