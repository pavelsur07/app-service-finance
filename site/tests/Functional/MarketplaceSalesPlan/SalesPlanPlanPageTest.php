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
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\FileFormField;

final class SalesPlanPlanPageTest extends WebTestCaseBase
{
    use ClockSensitiveTrait;

    private const COMPANY_ID = '11111111-1111-1111-1111-000000004101';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000004102';
    private const L_OZON = '33333333-3333-3333-3333-000000004101';
    private const L_WB = '33333333-3333-3333-3333-000000004102';
    private const FOREIGN = '33333333-3333-3333-3333-000000004109';
    private const PLAN_URL = '/marketplace/sales-plan/plan';

    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testMenuItemAndBothTabsOpen(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());

        $crawler = $client->request('GET', '/marketplace/sales-plan');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a.dropdown-item.active[href="/marketplace/sales-plan"]'), 'пункт «План-Факт» подсвечен');
        self::assertCount(0, $crawler->filter('a.dropdown-item.active[href="/marketplace"]'), '«Начисления» не подсвечены');
        self::assertCount(1, $crawler->filter('.nav-tabs a.active[href="/marketplace/sales-plan"]'));
        self::assertCount(1, $crawler->filter('.nav-tabs a[href="/marketplace/sales-plan/plan"]'));

        $crawler = $client->request('GET', self::PLAN_URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.nav-tabs a.active[href="/marketplace/sales-plan/plan"]'));
    }

    public function testPlanTabShowsMonthTotalsOfOwnCompanyAndListingsWithoutPlan(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2027-01-01', 50, 5_000_000, 0);
        $this->planDay(self::OTHER_COMPANY_ID, self::FOREIGN, '2026-12-01', 7, 700_000, 0);

        $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-12']);

        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('FOREIGN-SKU', (string) $client->getResponse()->getContent());
        $rows = $crawler->filter('tbody tr[data-plan-row]');
        self::assertCount(2, $rows, 'листинг без плана тоже в таблице');
        $ozon = $rows->first();
        self::assertSame(self::L_OZON, $ozon->attr('data-plan-row'), 'листинг с планом — первым');
        self::assertSame('5', $ozon->filter('[data-col="qty"]')->text());
        self::assertMatchesRegularExpression('/^1\s000,00$/u', $ozon->filter('[data-col="check"]')->text());
        self::assertMatchesRegularExpression('/^5\s000,00$/u', $ozon->filter('[data-col="amount"]')->text());
        self::assertMatchesRegularExpression('/^3\s000,00$/u', $ozon->filter('[data-col="gross"]')->text());
        self::assertSame('2', $ozon->filter('[data-col="days"]')->text());
        self::assertSame('—', $rows->last()->filter('[data-col="qty"]')->text());
        self::assertSame('5', $crawler->filter('tr[data-plan-total] [data-col="qty"]')->text());

        $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-12', 'channel' => 'wildberries']);
        self::assertCount(1, $crawler->filter('tbody tr[data-plan-row]'));
        self::assertSame(self::L_WB, $crawler->filter('tbody tr[data-plan-row]')->attr('data-plan-row'));

        $client->request('GET', self::PLAN_URL, ['month' => '2026-13']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testFillSelectedListingsAndAllByFilter(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $token = $this->fillToken($client);

        $client->request('POST', '/marketplace/sales-plan/plan/fill', [
            '_token' => $token, 'month' => '2026-12', 'listingIds' => [self::L_OZON], 'qty' => '31', 'check' => '1 000,50', 'cost' => '',
        ]);
        self::assertResponseRedirects(self::PLAN_URL.'?month=2026-12');
        self::assertSame([31, 3_101_550], $this->planSums(self::L_OZON));

        $client->request('POST', '/marketplace/sales-plan/plan/fill', [
            '_token' => $token, 'month' => '2026-12', 'channel' => 'wildberries', 'all' => '1', 'qty' => '10', 'check' => '500', 'cost' => '100',
        ]);
        self::assertResponseRedirects(self::PLAN_URL.'?month=2026-12&channel=wildberries');
        self::assertSame([10, 500_000], $this->planSums(self::L_WB));
        self::assertSame([31, 3_101_550], $this->planSums(self::L_OZON), '«все по фильтру» не трогает другой маркетплейс');
    }

    public function testFillWithForeignListingOrBadInputWritesNothing(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $token = $this->fillToken($client);

        $client->request('POST', '/marketplace/sales-plan/plan/fill', [
            '_token' => $token, 'month' => '2026-12', 'listingIds' => [self::L_OZON, self::FOREIGN], 'qty' => '31', 'check' => '100', 'cost' => '0',
        ]);
        self::assertResponseRedirects();
        $crawler = $client->followRedirect();
        self::assertStringContainsString('План не записан', $crawler->filter('.toast.text-bg-danger')->text());

        $client->request('POST', '/marketplace/sales-plan/plan/fill', [
            '_token' => $token, 'month' => '2026-12', 'listingIds' => [self::L_OZON], 'qty' => '2,5', 'check' => '100', 'cost' => '0',
        ]);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('целое число', $crawler->filter('.toast.text-bg-danger')->text());
        self::assertSame([0, 0], $this->planSums(self::L_OZON));
        self::assertSame([0, 0], $this->planSums(self::FOREIGN, self::OTHER_COMPANY_ID));

        $client->request('POST', '/marketplace/sales-plan/plan/fill', [
            '_token' => 'bad', 'month' => '2026-12', 'listingIds' => [self::L_OZON], 'qty' => '1', 'check' => '1', 'cost' => '0',
        ]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testShortHeadersAndRowLinkOpensDayPanelOfOwnListingOnly(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);

        $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-12']);
        self::assertSame('Прод., шт', trim($crawler->filter('thead th[data-column="qty"]')->text()));
        self::assertSame('Продажи по плану, шт', $crawler->filter('thead th[data-column="qty"]')->attr('title'));
        self::assertCount(0, $crawler->filter('[data-plan-panel]'), 'без edit панели нет');
        $link = $crawler->filter(sprintf('tr[data-plan-row="%s"] a[data-plan-edit]', self::L_OZON))->attr('href');
        self::assertStringContainsString('edit='.self::L_OZON, (string) $link);

        $crawler = $client->request('GET', (string) $link);
        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('[data-plan-panel].offcanvas.show');
        self::assertCount(1, $panel);
        self::assertCount(31, $panel->filter('tr[data-panel-day]'));
        self::assertSame('3', $panel->filter('input[name="days[2026-12-01]"]')->attr('value'));
        self::assertSame('', (string) $panel->filter('input[name="days[2026-12-03]"]')->attr('value'));
        self::assertSame('5', $panel->filter('input[name="qty"]')->attr('value'));
        self::assertSame('1000.00', $panel->filter('input[name="check"]')->attr('value'));
        self::assertSame('400.00', $panel->filter('input[name="cost"]')->attr('value'));
        self::assertSame('3', $panel->filter('input[name="was[2026-12-01]"]')->attr('value'), 'форма несёт показанный план — для проверки гонки');
        self::assertSame('Сохранить дни', trim($panel->filter('button[type="submit"]')->first()->text()), 'Enter в поле дня сохраняет дни, а не раскладывает месяц');
        self::assertNull($crawler->filter(sprintf('tr[data-plan-row="%s"] a[data-plan-edit]', self::L_OZON))->attr('title'), 'подсказка — полное название из строки, ссылка её не перекрывает');

        $client->submit($panel->selectButton('Разложить по дням')->form(['qty' => '31', 'check' => '100', 'cost' => '0']));
        self::assertResponseRedirects(self::PLAN_URL.'?month=2026-12');
        self::assertSame([31, 310_000], $this->planSums(self::L_OZON), '«Разложить по дням» панели = заполнение месяца одного листинга');
        self::assertSame([0, 0], $this->planSums(self::L_WB));

        foreach ([self::FOREIGN, 'not-a-uuid'] as $edit) {
            $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-12', 'edit' => $edit]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('[data-plan-panel]'), $edit);
            self::assertStringNotContainsString('FOREIGN-SKU', (string) $client->getResponse()->getContent());
        }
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
        $token = $this->panelToken($client);
        $post = [
            '_token' => $token, 'month' => '2026-12', 'listingId' => self::L_OZON, 'check' => '1 000,50', 'cost' => '400',
            'wasCheck' => '1000.00', 'wasCost' => '400.00',
            'days' => ['2026-12-01' => '4', '2026-12-02' => '0', '2026-12-05' => '1', '2026-12-06' => '', '2027-01-01' => '0'],
            'was' => ['2026-12-01' => '3', '2026-12-02' => '2', '2026-12-05' => '', '2026-12-06' => '1', '2027-01-01' => '9'],
        ];

        $client->request('POST', '/marketplace/sales-plan/plan/days', $post);
        self::assertResponseRedirects(self::PLAN_URL.'?month=2026-12');
        self::assertStringContainsString('сохранён', $client->followRedirect()->filter('.toast.text-bg-success')->text());
        self::assertSame([['2026-12-01', 4, 400_200, 160_000], ['2026-12-05', 1, 100_050, 40_000], ['2027-01-01', 9, 900_000, 0]], $this->planDays(self::L_OZON), '0 и пусто — день убран; новый чек — на все дни; другой месяц не тронут');
        self::assertSame([5, 500_000], $this->planSums(self::L_WB));

        $client->request('POST', '/marketplace/sales-plan/plan/days', $post);
        self::assertStringContainsString('Изменений по дням нет', $client->followRedirect()->filter('.toast')->text(), 'повтор (двойной клик) ничего не меняет');
    }

    public function testSaveDaysWithSamePricesTouchesOnlyChangedDaysAndKeepsConcurrentEdits(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 1, 10_000, 0);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 20_002, 0);
        $token = $this->panelToken($client);
        $shown = ['_token' => $token, 'month' => '2026-12', 'listingId' => self::L_OZON, 'check' => '100.01', 'cost' => '0.00', 'wasCheck' => '100.01', 'wasCost' => '0.00'];

        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-07', 3, 30_000, 0); // кто-то другой, пока панель открыта
        $client->request('POST', '/marketplace/sales-plan/plan/days', $shown + [
            'days' => ['2026-12-01' => '1', '2026-12-02' => '2', '2026-12-03' => '1', '2026-12-07' => ''],
            'was' => ['2026-12-01' => '1', '2026-12-02' => '2', '2026-12-03' => '', '2026-12-07' => ''],
        ]);
        self::assertStringContainsString('сохранён', $client->followRedirect()->filter('.toast.text-bg-success')->text());
        self::assertSame([['2026-12-01', 1, 10_000, 0], ['2026-12-02', 2, 20_002, 0], ['2026-12-03', 1, 10_001, 0], ['2026-12-07', 3, 30_000, 0]], $this->planDays(self::L_OZON), 'чек дней не выравнивается средним; чужая правка 07.12 цела');

        $client->request('POST', '/marketplace/sales-plan/plan/days', $shown + ['days' => ['2026-12-07' => '5'], 'was' => ['2026-12-07' => '']]);
        self::assertStringContainsString('план изменился', $client->followRedirect()->filter('.toast.text-bg-danger')->text());
        self::assertSame(3, $this->planDays(self::L_OZON)[3][1], 'день, изменённый другим, не перезаписан');
    }

    public function testSaveDaysWithBadInputOrForeignListingWritesNothing(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $token = $this->panelToken($client);

        foreach ([
            [self::L_OZON, ['2026-12-01' => '4', '2026-12-02' => 'x'], '1000', 'Продажи'],
            [self::L_OZON, ['2026-12-01' => '4'], '', 'средний чек'],
            [self::FOREIGN, ['2026-12-01' => '4'], '1000', 'не найден'],
        ] as [$listingId, $days, $check, $message]) {
            $client->request('POST', '/marketplace/sales-plan/plan/days', ['_token' => $token, 'month' => '2026-12', 'listingId' => $listingId, 'check' => $check, 'cost' => '0', 'days' => $days]);
            self::assertResponseRedirects();
            self::assertStringContainsStringIgnoringCase($message, $client->followRedirect()->filter('.toast.text-bg-danger')->text());
        }
        self::assertSame([['2026-12-01', 3, 300_000, 120_000]], $this->planDays(self::L_OZON));
        self::assertSame([0, 0], $this->planSums(self::FOREIGN, self::OTHER_COMPANY_ID));

        $client->request('POST', '/marketplace/sales-plan/plan/days', ['_token' => 'bad', 'month' => '2026-12', 'listingId' => self::L_OZON, 'check' => '1', 'cost' => '0', 'days' => ['2026-12-01' => '1']]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testExportUploadPreviewAndApply(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-02', 2, 200_000, 80_000);

        $client->request('GET', '/marketplace/sales-plan/plan/file', ['month' => '2026-12']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $client->getResponse()->headers->get('Content-Type'));
        $exported = $this->readXlsx((string) $client->getInternalResponse()->getContent());
        self::assertCount(62, $exported, 'два листинга × 31 день');
        $planned = current(array_filter($exported, static fn (SalesPlanFileRow $row): bool => self::L_OZON === $row->listingId && '2026-12-02' === $row->date));
        self::assertInstanceOf(SalesPlanFileRow::class, $planned);
        self::assertSame(['2', '1000', '400'], [$planned->qty, $planned->check, $planned->unitCost]);

        $file = $this->planFile([
            new SalesPlanExportRow(self::L_OZON, 'ozon', null, 'SKU-4101', '', null, '2026-12-01', 4, 150_000, 50_000),
            new SalesPlanExportRow(self::L_OZON, 'ozon', null, 'SKU-4101', '', null, '2026-12-02', 0, null, null),
            new SalesPlanExportRow(self::FOREIGN, 'ozon', null, 'FOREIGN-SKU', '', null, '2026-12-01', 1, 100, 0),
        ]);
        $preview = $this->upload($client, $file);

        self::assertResponseIsSuccessful();
        self::assertSame('1', $preview->filter('[data-import-count="new"]')->text());
        self::assertSame('1', $preview->filter('[data-import-count="deleted"]')->text());
        self::assertCount(1, $preview->filter('[data-import-errors] tbody tr'), 'чужой листинг — строка с ошибкой');
        self::assertSame([2, 200_000], $this->planSums(self::L_OZON), 'предпросмотр ничего не пишет');

        $client->submit($preview->selectButton('Применить')->form());
        self::assertResponseRedirects(self::PLAN_URL.'?month=2026-12');
        self::assertSame([4, 600_000], $this->planSums(self::L_OZON));
        self::assertSame([0, 0], $this->planSums(self::FOREIGN, self::OTHER_COMPANY_ID));
    }

    public function testApplyAfterPlanChangedIsRejected(): void
    {
        $client = static::createClient();
        $this->login($client, $this->seed());
        $file = $this->planFile([new SalesPlanExportRow(self::L_OZON, 'ozon', null, 'SKU-4101', '', null, '2026-12-01', 4, 150_000, 0)]);
        $preview = $this->upload($client, $file);
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 9, 900_000, 0);

        $client->submit($preview->selectButton('Применить')->form());
        $crawler = $client->followRedirect();

        self::assertStringContainsString('План изменился', $crawler->filter('.toast.text-bg-danger')->text());
        self::assertSame([9, 900_000], $this->planSums(self::L_OZON));
    }

    public function testBaseMonthPrefillsPanelFromFactAndFillWritesIt(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-15 12:00', new \DateTimeZone('Europe/Moscow')));
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->seedFacts();
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);

        $panel = $client->request('GET', self::PLAN_URL, ['month' => '2026-12', 'channel' => 'ozon', 'edit' => self::L_OZON])->filter('[data-plan-panel]');
        $options = $panel->filter('select[name="base"] option')->each(static fn (Crawler $option): string => (string) $option->attr('value'));
        self::assertCount(12, $options);
        self::assertSame(['2026-11', '2025-12'], [$options[0], $options[11]], '12 месяцев до месяца плана, новые первыми');
        self::assertCount(0, $panel->filter('[data-base-suggestion]'), 'без base ничего не подставлено');
        self::assertSame('3', $panel->filter('input[name="qty"]')->attr('value'));

        $crawler = $client->submit($panel->selectButton('Подставить')->form(['base' => '2026-11']));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('channel=ozon', (string) $client->getRequest()->getUri(), 'фильтр страницы сохраняется');
        $panel = $crawler->filter('[data-plan-panel]');
        self::assertSame('6', $panel->filter('input[name="qty"]')->attr('value'), 'выкуплено за ноябрь: заказанные без выкупа и чужая компания не в счёт');
        self::assertSame('1000.50', $panel->filter('input[name="check"]')->attr('value'));
        self::assertSame('400.00', $panel->filter('input[name="cost"]')->attr('value'), 'цена листинга на 01.12, не на 01.11');
        self::assertSame('2026-11', $panel->filter('select[name="base"] option[selected]')->attr('value'));
        self::assertStringContainsString('за ноябрь 2026', $panel->filter('[data-base-suggestion]')->text());
        self::assertStringContainsString('ещё дозревает', $panel->filter('[data-base-maturing]')->text());
        self::assertSame([3, 300_000], $this->planSums(self::L_OZON), 'подстановка ничего не пишет');

        $client->submit($panel->selectButton('Сохранить дни')->form());
        self::assertResponseRedirects();
        self::assertStringContainsString('записывает «Разложить по дням»', $client->followRedirect()->filter('.toast.text-bg-danger')->text());
        self::assertSame([['2026-12-01', 3, 300_000, 120_000]], $this->planDays(self::L_OZON), 'Enter / «Сохранить дни» не пишет чек основы мимо её штук');

        $client->submit($panel->selectButton('Разложить по дням')->form());
        self::assertResponseRedirects(self::PLAN_URL.'?month=2026-12&channel=ozon');
        self::assertSame([6, 600_300], $this->planSums(self::L_OZON));
        self::assertSame(240_000, array_sum(array_column($this->planDays(self::L_OZON), 3)));
        self::assertSame([0, 0], $this->planSums(self::L_WB));
    }

    public function testBaseMonthClosedEmptyOrOutOfListDoesNotPrefill(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-15 12:00', new \DateTimeZone('Europe/Moscow')));
        $client = static::createClient();
        $this->login($client, $this->seed());
        $this->seedFacts();
        $this->planDay(self::COMPANY_ID, self::L_OZON, '2026-12-01', 3, 300_000, 120_000);
        $panel = fn (array $query): Crawler => $client->request('GET', self::PLAN_URL, $query + ['month' => '2026-12', 'edit' => self::L_OZON])->filter('[data-plan-panel]');

        $october = $panel(['base' => '2026-10']);
        self::assertSame('2', $october->filter('input[name="qty"]')->attr('value'));
        self::assertSame('900.00', $october->filter('input[name="check"]')->attr('value'));
        self::assertCount(0, $october->filter('[data-base-maturing], [data-base-incomplete]'), 'октябрь закрыт и полон');

        $september = $panel(['base' => '2026-09']);
        self::assertStringContainsString('За сентябрь 2026 продаж нет', $september->filter('[data-base-empty]')->text());
        self::assertCount(1, $september->filter('[data-base-incomplete]'), 'факт Ozon начинается с 01.10');
        self::assertCount(0, $september->filter('[data-base-suggestion]'));
        self::assertSame(['3', '1000.00', '400.00'], $september->filter('input[name="qty"], input[name="check"], input[name="cost"]')->each(static fn (Crawler $input): string => (string) $input->attr('value')), '0 шт не подставляется — в полях план месяца');

        foreach (['2026-12', '2027-01', '2025-11', 'abc'] as $base) {
            $other = $panel(['base' => $base]);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $other, $base);
            self::assertCount(0, $other->filter('[data-base-suggestion], [data-base-empty]'), $base);
        }

        $future = $panel(['month' => '2027-02']);
        self::assertSame('2026-11', $future->filter('select[name="base"] option')->first()->attr('value'), 'не позже прошлого месяца');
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

        $crawler = $client->request('GET', self::PLAN_URL);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('form[action="/marketplace/sales-plan/plan/fill"]'), 'без права записи формы нет');
        $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-12', 'edit' => self::L_OZON]);
        self::assertCount(1, $crawler->filter('[data-plan-panel]'), 'дни видны и без права записи');
        self::assertCount(0, $crawler->filter('[data-plan-panel] form, [data-plan-panel] input'), '…но только для чтения');
        $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-12', 'edit' => self::L_OZON, 'base' => '2026-11']);
        self::assertCount(0, $crawler->filter('[data-plan-panel] select, [data-base-suggestion], [data-base-empty]'), 'подстановка — только с правом записи');
        $client->request('GET', '/marketplace/sales-plan/plan/file');
        self::assertResponseIsSuccessful();

        foreach (['/fill', '/days', '/file/upload', '/file/apply'] as $path) {
            $client->request('POST', self::PLAN_URL.$path);
            self::assertResponseStatusCodeSame(403, $path);
        }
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

    private function upload(KernelBrowser $client, string $file): Crawler
    {
        $form = $client->request('GET', self::PLAN_URL, ['month' => '2026-12'])->filter('form[action="/marketplace/sales-plan/plan/file/upload"]')->form();
        $field = $form['plan_file'];
        self::assertInstanceOf(FileFormField::class, $field);
        $field->upload($file);

        return $client->submit($form);
    }

    private function login(KernelBrowser $client, User $user): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
    }

    private function fillToken(KernelBrowser $client): string
    {
        return (string) $client->request('GET', self::PLAN_URL)->filter('form[action="/marketplace/sales-plan/plan/fill"] input[name="_token"]')->attr('value');
    }

    private function panelToken(KernelBrowser $client): string
    {
        return (string) $client->request('GET', self::PLAN_URL, ['month' => '2026-12', 'edit' => self::L_OZON])->filter('[data-plan-panel] form input[name="_token"]')->attr('value');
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
