<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceFunnel;

use App\Company\Entity\User;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class FunnelApiTest extends WebTestCaseBase
{
    private const URL = '/api/marketplace-funnel';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000971';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000000972';

    public function testReturnsStagesConversionsAndNullForMissingStage(): void
    {
        $client = $this->login();
        foreach (['2026-11-10', '2026-11-11'] as $date) {
            $this->row(self::COMPANY_ID, 'ozon', 'oz-1', $date, 'SKU-971', ['impressions' => 1000, 'card_views' => 200, 'cart_adds' => 40, 'orders' => 10, 'revenue_minor' => 1500050, 'buyouts' => 8, 'cancels' => 0]);
        }
        $this->row(self::COMPANY_ID, 'wildberries', 'wb-1', '2026-11-10', '555', ['card_views' => 50, 'cart_adds' => 5, 'orders' => 1, 'revenue_minor' => 99900, 'buyouts' => 1]);
        $this->row(self::OTHER_COMPANY_ID, 'ozon', 'oz-9', '2026-11-10', 'FOREIGN-SKU', ['impressions' => 77777, 'orders' => 7]);
        $this->day(self::COMPANY_ID, 'ozon', 'oz-1', '2026-11-12', false);

        $json = $this->api($client, ['from' => '2026-11-10', 'to' => '2026-11-12', 'company' => self::COMPANY_ID]);

        self::assertSame(['SKU-971', '555'], array_column($json['rows'], 'sku'), 'по заказам; чужой компании нет, товар без листинга не отброшен');
        [$ozon, $wb] = $json['rows'];
        self::assertSame(['ozon', 'Платье'], [$ozon['channel'], $ozon['title']]);
        self::assertSame(['impressions' => 2000, 'card_views' => 400, 'cart_adds' => 80, 'orders' => 20, 'revenue' => '30001.00', 'buyouts' => 16, 'cancels' => 0, 'returns' => null], $ozon['stages']);
        self::assertEquals(['card_views' => 20, 'cart_adds' => 20, 'orders' => 25, 'buyouts' => 80, 'cancels' => 0], $ozon['conversions']);
        self::assertNull($wb['title']);
        self::assertNull($wb['stages']['impressions'], 'у WB нет показов — не ноль');
        self::assertNull($wb['conversions']['card_views']);
        self::assertSame([21, '31000.00', 2000], [$json['total']['orders'], $json['total']['revenue'], $json['total']['impressions']]);
        self::assertSame([3, 1], [$json['days'], $json['unavailable_days']], 'дни с данными и дни без тарифа отдельно');
        self::assertSame([['ozon', 'wildberries'], ['total'], 2, 1, 50], [$json['channels'], $json['sources'], $json['total_rows'], $json['page'], $json['limit']]);
    }

    public function testFiltersSortsAndPages(): void
    {
        $client = $this->login();
        $this->row(self::COMPANY_ID, 'ozon', 'oz-1', '2026-11-10', 'SKU-971', ['impressions' => 10, 'orders' => 1]);
        $this->row(self::COMPANY_ID, 'ozon', 'oz-1', '2026-11-10', 'SKU-972', ['impressions' => 5, 'orders' => 3]);
        $this->row(self::COMPANY_ID, 'wildberries', 'wb-1', '2026-11-10', '555', ['card_views' => 50, 'orders' => 2]);
        $period = ['from' => '2026-11-10', 'to' => '2026-11-10'];
        $skus = fn (array $query): array => array_column($this->api($client, $period + $query)['rows'], 'sku');

        self::assertSame(['555'], $skus(['channel' => 'wildberries']));
        self::assertSame(['SKU-971'], $skus(['q' => ' плат ']), 'поиск по названию листинга');
        self::assertSame(['SKU-971', '555', 'SKU-972'], $skus(['dir' => 'asc']));
        self::assertSame(['SKU-972', 'SKU-971', '555'], $skus(['sort' => 'impressions', 'dir' => 'asc']), 'нет данных — в конце и по возрастанию');
        $second = $this->api($client, $period + ['limit' => '2', 'page' => '2']);
        self::assertSame([['SKU-971'], 3, 6], [array_column($second['rows'], 'sku'), $second['total_rows'], $second['total']['orders']], 'итог — по всему отбору, не по странице');
    }

    public function testSearchSourceIsSeparateFromTotals(): void
    {
        $client = $this->login();
        $period = ['from' => '2026-11-10', 'to' => '2026-11-11'];
        $this->row(self::COMPANY_ID, 'wildberries', 'wb-1', '2026-11-10', '555', ['card_views' => 50, 'orders' => 4]);
        self::assertSame(['total'], $this->api($client, $period)['sources']);

        $this->row(self::COMPANY_ID, 'wildberries', 'wb-1', '2026-11-10', '555', ['card_views' => 20, 'orders' => 1], 'search');
        $this->day(self::COMPANY_ID, 'wildberries', 'wb-2', '2026-11-10', false, 'search');

        $all = $this->api($client, $period);
        self::assertSame([4, 0, ['search', 'total']], [$all['total']['orders'], $all['unavailable_days'], $all['sources']], 'поиск — часть общих переходов: в «всего» не складывается');
        $search = $this->api($client, $period + ['source' => 'search']);
        self::assertSame([1, 20, 1], [$search['total']['orders'], $search['rows'][0]['stages']['card_views'], $search['unavailable_days']]);
    }

    public function testRejectsBadFilters(): void
    {
        $client = $this->login();
        $cases = [
            [['from' => '2026-11-12', 'to' => '2026-11-10'], 'invalid_report_filter'],
            [['from' => '2025-01-01', 'to' => '2026-11-10'], 'invalid_report_filter'],
            [['channel' => 'avito'], 'invalid_report_filter'],
            [['source' => 'ads'], 'invalid_report_filter'],
            [['source' => '0'], 'invalid_report_filter'],
            [['page' => '2'], 'page_out_of_range'],
            [['from' => '10.11.2026'], 'validation_failed'],
            [['sort' => 'price'], 'validation_failed'],
            [['limit' => '201'], 'validation_failed'],
        ];
        foreach ($cases as [$query, $code]) {
            $error = $this->api($client, $query, 422)['error'];
            self::assertSame($code, $error['code'], json_encode($query, \JSON_THROW_ON_ERROR));
            self::assertNotSame('', $error['message']);
        }
        self::assertSame('company_changed', $this->api($client, ['company' => self::OTHER_COMPANY_ID], 409)['error']['code']);
        $client->request('GET', self::URL.'/export', ['company' => self::OTHER_COMPANY_ID]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testExportsAllRowsAsTextSafeXlsx(): void
    {
        $client = $this->login();
        $this->row(self::COMPANY_ID, 'ozon', 'oz-1', '2026-11-10', 'SKU-971', ['impressions' => 10, 'orders' => 1]);
        $this->row(self::COMPANY_ID, 'wildberries', 'wb-1', '2026-11-10', '=1+1', ['card_views' => 50, 'orders' => 2]);
        $this->row(self::OTHER_COMPANY_ID, 'ozon', 'oz-9', '2026-11-10', 'FOREIGN-SKU', ['orders' => 7]);

        $client->request('GET', self::URL.'/export', ['from' => '2026-11-10', 'to' => '2026-11-10', 'limit' => '1']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('spreadsheetml', (string) $client->getResponse()->headers->get('Content-Type'));
        // файл удаляется после отправки — содержимое берётся из ответа клиента
        $file = (string) tempnam(sys_get_temp_dir(), 'mfn-test-');
        file_put_contents($file, $client->getInternalResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($file);
        self::assertStringContainsString('=1+1', $sheet);
        self::assertStringContainsString('SKU-971', $sheet, 'файл — весь отбор, без страниц');
        self::assertStringNotContainsString('<f>', $sheet, 'идентификатор товара на «=» — текст, не формула');
        self::assertStringNotContainsString('FOREIGN-SKU', $sheet);
    }

    public function testAnonymousGetsNoData(): void
    {
        $client = static::createClient();
        foreach (['', '/export'] as $path) {
            $client->request('GET', self::URL.$path);
            self::assertFalse($client->getResponse()->isSuccessful(), $path);
        }
    }

    private function login(): KernelBrowser
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        return $client;
    }

    /**
     * @param array<string, string> $query
     *
     * @return array<string, mixed>
     */
    private function api(KernelBrowser $client, array $query, int $status = 200): array
    {
        $client->request('GET', self::URL, $query);
        self::assertResponseStatusCodeSame($status);

        return json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function seed(): User
    {
        $owner = UserBuilder::aUser()->withEmail('mfn-page@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->persist(MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace(MarketplaceType::OZON)->withMarketplaceSku('SKU-971')->withName('Платье')->build());
        $em->flush();

        return $owner;
    }

    /**
     * @param array<string, int> $values
     */
    private function row(string $companyId, string $channel, string $connection, string $date, string $sku, array $values, string $source = 'total'): void
    {
        static::getContainer()->get(Connection::class)->insert('mfn_row', [
            'company_id' => $companyId, 'channel' => $channel, 'connection_ref' => $connection, 'operation_date' => $date, 'marketplace_sku' => $sku, 'source' => $source,
        ] + $values);
        $this->day($companyId, $channel, $connection, $date, true, $source);
    }

    private function day(string $companyId, string $channel, string $connection, string $date, bool $available, string $source = 'total'): void
    {
        static::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO mfn_day (company_id, channel, connection_ref, operation_date, source, facts_revision, rules_version, available, row_count, control_sum, translated_at)
             VALUES (?, ?, ?, ?, ?, 1, '1', ?, 0, 0, '2026-11-18 10:00:00') ON CONFLICT DO NOTHING",
            [$companyId, $channel, $connection, $date, $source, $available ? 'true' : 'false'],
        );
    }
}
