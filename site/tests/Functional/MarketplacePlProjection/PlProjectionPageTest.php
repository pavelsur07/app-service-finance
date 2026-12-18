<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplacePlProjection;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Finance\Enum\PLFlow;
use App\MarketplacePlProjection\Application\Action\SyncTemplateAction;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use Ramsey\Uuid\Uuid;

final class PlProjectionPageTest extends WebTestCaseBase
{
    private const URL = '/marketplace/economics/pl?from=2026-11-01&to=2026-11-10';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000981';
    private const OTHER_ID = '11111111-1111-1111-1111-000000000982';

    public function testShowsTreeFromCanonWithUnmappedAndExcludedAndOnlyOwnData(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $this->op(self::COMPANY_ID, 'ozon', 'sale', 'ozon:field:sale_amount', 100000);
        $this->op(self::COMPANY_ID, 'ozon', 'commission', 'ozon:field:commission', -15000);
        $this->op(self::COMPANY_ID, 'ozon', 'logistics_to', 'ozon:service:32', -5000);
        $this->op(self::COMPANY_ID, 'ozon', 'spp', 'ozon:field:bonus', 20000);
        $this->op(self::COMPANY_ID, 'ozon', 'service_correction', 'ozon:service:18', -1200);
        $this->op(self::COMPANY_ID, 'ozon', 'sale', 'ozon:field:sale_amount', 77700, '2026-11-11');
        $this->op(self::OTHER_ID, 'ozon', 'sale', 'ozon:field:sale_amount', 999900);
        foreach ([[self::COMPANY_ID, '2026-11-05', -30000, 1], [self::COMPANY_ID, '2026-11-11', -77700, 0], [self::OTHER_ID, '2026-11-05', -99900, 0]] as [$company, $date, $cost, $without]) {
            static::getContainer()->get(Connection::class)->insert('me_day', ['company_id' => $company, 'channel' => 'ozon', 'connection_ref' => 'cab-1', 'operation_date' => $date,
                'rules_version' => 'economics-2', 'canon_minor' => 0, 'unallocated_minor' => 0, 'cost_price_minor' => $cost, 'without_cost_price' => $without, 'line_count' => 1,
                'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00']);
        }
        // себестоимость возвратов 50 ₽ внутри нетто −300 ₽; вне периода и чужая компания — мимо
        foreach ([[self::COMPANY_ID, '2026-11-05', 5000], [self::COMPANY_ID, '2026-11-11', 7700], [self::OTHER_ID, '2026-11-05', 9900]] as [$company, $date, $amount]) {
            static::getContainer()->get(Connection::class)->insert('me_day_line', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'channel' => 'ozon', 'connection_ref' => 'cab-1',
                'operation_date' => $date, 'listing_id' => Uuid::uuid7()->toString(), 'measure' => 'cost_price_return', 'level' => 'cost_price', 'amount_minor' => $amount, 'quantity' => 1, 'allocation_key' => null]);
        }
        (static::getContainer()->get(SyncTemplateAction::class))(self::COMPANY_ID, true);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $crawler = $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('nav[aria-label="Отчёт"] .nav-link.active[aria-current="page"]', 'ОПиУ');
        $revenue = $crawler->filter('tr[data-row-code="REV_NOT_SPP"]')->text();
        self::assertMatchesRegularExpression('/1\s000,00.*0,00.*1\s000,00/u', $revenue, 'новый, текущий, разница');
        self::assertStringContainsString('(150,00)', $crawler->filter('tr[data-row-code="COGS_MP_COMMISSION"]')->text());
        self::assertMatchesRegularExpression('/800,00/u', $crawler->filter('tr[data-row-code="REV_SPP_SALES"]')->text(), 'продажа 1000 − СПП 200');
        // себестоимость двумя строками: продано −350, возвращено +50, нетто −300 как раньше
        self::assertStringContainsString('(350,00)', $crawler->filter('tr[data-row-code="COGS_PRODUCT_REV"]')->text());
        self::assertMatchesRegularExpression('/^COGS_PRODUCT_RET 50,00 0,00 50,00$/u', trim($crawler->filter('tr[data-row-code="COGS_PRODUCT_RET"]')->text()));
        self::assertSelectorTextContains('[data-pl-no-cost]', 'в 1 дн.');
        self::assertSelectorNotExists('[data-pl-missing-codes]');
        // структура — как в справочнике до СМ3: пустая статья на месте, строки ниже СМ3 — отдельным списком
        self::assertSame(['REV_NOT_SPP', 'COGS_MP_COMMISSION', 'REV_SPP_SALES', 'COGS_PRODUCT_REV', 'COGS_PRODUCT_RET', 'COGS_ACQUIRING', 'CM3'], $crawler->filter('[data-pl-projection] tbody tr')->each(static fn ($r): string => (string) $r->attr('data-row-code')));
        self::assertStringContainsString('(12,00)', $crawler->filter('[data-pl-below] tr[data-row-code="OVERHEAD_ADMIN_BANK"]')->text());
        self::assertSelectorNotExists('[data-pl-no-boundary]');
        self::assertCount(5, $client->request('GET', self::URL.'&hide_empty=1')->filter('[data-pl-projection] tbody tr'), 'без пустых: эквайринг и СМ3 без формулы');
        $client->request('GET', self::URL.'&hide_empty=1&export=xls');
        $sheet = $this->xls($client->getInternalResponse()->getContent());
        $byCode = array_column($sheet, 1, 0);
        self::assertEquals([-350, 50], [$byCode['COGS_PRODUCT_REV'] ?? null, $byCode['COGS_PRODUCT_RET'] ?? null], 'XLS: обе строки себестоимости');
        $crawler = $client->request('GET', self::URL);
        self::assertStringNotContainsString('777', $crawler->filter('[data-pl-projection]')->text(), 'день вне периода');
        self::assertStringNotContainsString('999', $crawler->text(), 'чужая компания');

        $identity = $crawler->filter('[data-pl-identity]')->text();
        self::assertMatchesRegularExpression('/Всего операций за период: 988,00 ₽/u', $identity);
        self::assertMatchesRegularExpression('/На статьи ОПиУ: 838,00 ₽; исключено из ОПиУ: 200,00 ₽; не сопоставлено: −50,00 ₽/u', $identity);
        self::assertStringContainsString('ozon:service:32', $crawler->filter('[data-pl-lines="unmapped"]')->text());
        self::assertStringContainsString('ozon:field:bonus', $crawler->filter('[data-pl-lines="excluded"]')->text());

        $crawler = $client->request('GET', self::URL.'&channel=wildberries&hide_empty=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-pl-projection] tbody', 'За период нет сумм.');
        self::assertSelectorNotExists('[data-pl-lines]');
    }

    public function testWithoutReturnsCostLeafCostStaysNetAndCodeIsWarned(): void
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $db = static::getContainer()->get(Connection::class);
        $db->executeStatement("DELETE FROM pl_categories WHERE company_id = ? AND code = 'COGS_PRODUCT_RET'", [self::COMPANY_ID]);
        $db->insert('me_day', ['company_id' => self::COMPANY_ID, 'channel' => 'ozon', 'connection_ref' => 'cab-1', 'operation_date' => '2026-11-05',
            'rules_version' => 'economics-7', 'canon_minor' => 0, 'unallocated_minor' => 0, 'cost_price_minor' => -30000, 'without_cost_price' => 0, 'line_count' => 2,
            'currency' => 'RUB', 'refreshed_at' => '2026-11-14 10:00:00']);
        $db->insert('me_day_line', ['id' => Uuid::uuid7()->toString(), 'company_id' => self::COMPANY_ID, 'channel' => 'ozon', 'connection_ref' => 'cab-1',
            'operation_date' => '2026-11-05', 'listing_id' => Uuid::uuid7()->toString(), 'measure' => 'cost_price_return', 'level' => 'cost_price', 'amount_minor' => 5000, 'quantity' => 1, 'allocation_key' => null]);

        $crawler = $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('(300,00)', $crawler->filter('tr[data-row-code="COGS_PRODUCT_REV"]')->text(), 'нетто одной суммой');
        self::assertSelectorTextContains('[data-pl-missing-codes]', 'COGS_PRODUCT_RET');

        $db->executeStatement("DELETE FROM me_day_line WHERE company_id = ? AND measure = 'cost_price_return'", [self::COMPANY_ID]);
        $client->request('GET', self::URL);
        self::assertSelectorNotExists('[data-pl-missing-codes]', 'без возвратов предупреждать не о чем');
    }

    public function testDownloadsOnlyVisibleArticlesAndNewValuesForAppliedFilters(): void
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $this->op(self::COMPANY_ID, 'ozon', 'commission', 'ozon:field:commission', -15025);
        $this->op(self::COMPANY_ID, 'ozon', 'service_correction', 'ozon:service:18', -1200);
        $this->op(self::COMPANY_ID, 'wildberries', 'commission', 'ozon:field:commission', -99900);
        $this->op(self::COMPANY_ID, 'ozon', 'commission', 'ozon:field:commission', -99900, '2026-11-11');
        $this->op(self::OTHER_ID, 'ozon', 'commission', 'ozon:field:commission', -99900);
        (static::getContainer()->get(SyncTemplateAction::class))(self::COMPANY_ID, true);

        $crawler = $client->request('GET', self::URL.'&channel=ozon&hide_empty=1');
        $link = $crawler->selectLink('Скачать XLS')->link();
        $client->click($link);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/vnd.ms-excel');
        self::assertMatchesRegularExpression('/^attachment;.*\.xls"?$/', (string) $client->getResponse()->headers->get('Content-Disposition'));
        parse_str((string) parse_url($link->getUri(), \PHP_URL_QUERY), $query);
        self::assertSame('ozon', $query['channel']);
        self::assertSame('2026-11-01', $query['from']);
        self::assertSame('2026-11-10', $query['to']);
        $file = tempnam(sys_get_temp_dir(), 'pl-export');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, $client->getInternalResponse()->getContent());
            $book = (new Xls())->load($file);
            self::assertSame(1, $book->getSheetCount());
            self::assertSame([['Статья', 'Новый расчёт'], ['COGS_MP_COMMISSION', -150.25]], $book->getActiveSheet()->toArray(null, false, false));
        } finally {
            unlink($file);
        }
    }

    public function testBadPeriodFallsBackToCurrentMonthWithMessage(): void
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        $client->request('GET', '/marketplace/economics/pl?from=2026-11-10&to=2026-11-01');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-warning', 'Показан текущий месяц');

        $client->request('GET', '/marketplace/economics/pl?from=мусор&channel=нет');
        self::assertResponseIsSuccessful();
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', self::URL);

        self::assertResponseRedirects();
    }

    private function seed(): User
    {
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('mpp@example.test')->build();
        $other = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('mpp-other@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist($other);
        $em->persist($company);
        $em->persist(CompanyBuilder::aCompany()->withId(self::OTHER_ID)->withOwner($other)->build());
        $categories = [
            $this->category($company, 'REV_NOT_SPP', PLFlow::INCOME),
            $this->category($company, 'COGS_MP_COMMISSION', PLFlow::EXPENSE),
            $this->category($company, 'REV_SPP_SALES', PLFlow::INCOME),
            $this->category($company, 'COGS_PRODUCT_REV', PLFlow::EXPENSE),
            $this->category($company, 'COGS_PRODUCT_RET', PLFlow::INCOME),
            $this->category($company, 'COGS_ACQUIRING', PLFlow::EXPENSE),
            PLCategoryBuilder::aPLCategory()->forCompany($company)->withName('CM3')->withCode('CM3')->withType(\App\Finance\Enum\PLCategoryType::KPI)->withFlow(PLFlow::NONE)->build(),
            $this->category($company, 'OVERHEAD_ADMIN_BANK', PLFlow::EXPENSE),
        ];
        // дерево сортируется только по sortOrder: при равном порядке PostgreSQL отдаёт строки как придётся,
        // и CM3 мог оказаться первым — тогда строк «до границы» нет (падал в CI в зависимости от соседей)
        foreach ($categories as $i => $category) {
            $em->persist($category->setSortOrder($i));
        }
        $em->flush();

        return $owner;
    }

    /** @return array<array<mixed>> */
    private function xls(string $content): array
    {
        $file = tempnam(sys_get_temp_dir(), 'pl-export');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, $content);

            return (new Xls())->load($file)->getActiveSheet()->toArray(null, false, false);
        } finally {
            unlink($file);
        }
    }

    private function category(Company $company, string $code, PLFlow $flow): \App\Finance\Entity\PLCategory
    {
        return PLCategoryBuilder::aPLCategory()->forCompany($company)->withName($code)->withCode($code)->withFlow($flow)->build();
    }

    private function op(string $company, string $channel, string $kind, string $sourceType, int $amount, string $date = '2026-11-05'): void
    {
        static::getContainer()->get(Connection::class)->insert('mo_operation', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'channel' => $channel,
            'connection_ref' => 'cab-1', 'operation_date' => $date, 'source_type' => $sourceType, 'kind' => $kind, 'amount_minor' => $amount, 'currency' => 'RUB',
            'source_refs' => '[]', 'rules_version' => 'test', 'created_at' => '2026-11-14 10:00:00']);
    }
}
