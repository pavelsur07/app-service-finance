<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceFunnel;

use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

/** Shell React-острова «Воронка продаж»; отчёт и файл — FunnelApiTest. */
final class FunnelPageTest extends WebTestCaseBase
{
    private const URL = '/marketplace/funnel';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000971';

    public function testRendersIslandWithPropsAndRedirectsOldXlsxLink(): void
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withEmail('mfn-page@example.test')->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist(CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build());
        $em->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        // прежняя ссылка с неизвестной сортировкой открывается: параметры разбирает остров
        $crawler = $client->request('GET', self::URL, ['from' => '2026-11-10', 'sort' => 'impressions_search']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('aside .dropdown-item.active', 'Воронка продаж');
        $props = json_decode((string) $crawler->filter('[data-island="marketplace-funnel"]')->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        $today = new \DateTimeImmutable('today');
        self::assertSame([
            'companyId' => self::COMPANY_ID,
            'defaultFrom' => $today->modify('-30 days')->format('Y-m-d'),
            'defaultTo' => $today->modify('-1 day')->format('Y-m-d'),
            'channelLabels' => ['ozon' => 'Ozon', 'wildberries' => 'WB'],
            'sourceLabels' => ['total' => 'Все переходы', 'search' => 'Из поиска (WB)'],
            'routes' => ['api' => '/api/marketplace-funnel', 'export' => '/api/marketplace-funnel/export'],
        ], $props);

        $client->request('GET', self::URL, ['from' => '2026-11-10', 'to' => '2026-11-11', 'channel' => 'ozon', 'page' => '2', 'format' => 'xlsx']);
        self::assertResponseRedirects('/api/marketplace-funnel/export?from=2026-11-10&to=2026-11-11&channel=ozon');

        // неизвестные сортировка и направление у прежней ссылки — по умолчанию, а не 422
        $client->request('GET', self::URL, ['sort' => 'impressions_search', 'dir' => 'up', 'format' => 'xlsx']);
        self::assertResponseRedirects('/api/marketplace-funnel/export');
        $client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', self::URL);
        self::assertResponseRedirects();
    }
}
