<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceSalesPlan;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/** Оболочки React-островов «План-Факт продаж»; данные и запись — SalesPlanReportApiTest и SalesPlanPlanApiTest. */
final class SalesPlanPageTest extends WebTestCaseBase
{
    use ClockSensitiveTrait;

    private const COMPANY_ID = '11111111-1111-1111-1111-000000006201';
    private const REPORT_URL = '/marketplace/sales-plan';
    private const PLAN_URL = '/marketplace/sales-plan/plan';

    public function testReportRendersIslandWithProps(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-02-10 12:00', new \DateTimeZone('Europe/Moscow')));
        $client = $this->client();

        // неверные параметры разбирает остров: оболочка открывается
        $crawler = $client->request('GET', self::REPORT_URL, ['from' => '2026-02-30']);
        self::assertResponseIsSuccessful();
        self::assertMenuItemActive($crawler);
        self::assertSame([
            'companyId' => self::COMPANY_ID,
            'channelLabels' => ['ozon' => 'Ozon', 'wildberries' => 'Wildberries'],
            'tags' => [],
            'pages' => ['report' => '/marketplace/sales-plan', 'plan' => '/marketplace/sales-plan/plan'],
            'defaultFrom' => '2026-02-01',
            'defaultTo' => '2026-02-28',
            'closeDays' => 30,
            'maxDays' => 366,
            'maxSkus' => 500,
            'routes' => [
                'api' => '/api/marketplace-sales-plan/report',
                'export' => '/api/marketplace-sales-plan/report/export',
                'skus' => '/api/marketplace-sales-plan/report/skus',
            ],
        ], $this->props($crawler, 'marketplace-sales-plan-report'));
    }

    public function testOldXlsxLinkLeadsToExport(): void
    {
        $client = $this->client();

        $client->request('GET', self::REPORT_URL, ['from' => '2026-01-01', 'to' => '2026-01-31', 'view' => 'listings', 'sort' => 'unknown', 'page' => '2', 'format' => 'xlsx']);
        self::assertResponseRedirects('/api/marketplace-sales-plan/report/export?from=2026-01-01&to=2026-01-31&view=listings&sort=unknown');
        $client->followRedirect();
        self::assertResponseIsSuccessful('неизвестная сортировка прежней ссылки — по умолчанию');
    }

    public function testPlanRendersIslandWithProps(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-02-10 12:00', new \DateTimeZone('Europe/Moscow')));
        $client = $this->client();

        $crawler = $client->request('GET', self::PLAN_URL, ['month' => '2026-13']);
        self::assertResponseIsSuccessful();
        self::assertMenuItemActive($crawler);
        $props = $this->props($crawler, 'marketplace-sales-plan-plan');
        self::assertNotEmpty($props['csrfToken']);
        unset($props['csrfToken']);
        self::assertSame([
            'companyId' => self::COMPANY_ID,
            'channelLabels' => ['ozon' => 'Ozon', 'wildberries' => 'Wildberries'],
            'tags' => [],
            'pages' => ['report' => '/marketplace/sales-plan', 'plan' => '/marketplace/sales-plan/plan'],
            'defaultMonth' => '2026-02',
            'canWrite' => true,
            'maxFileRows' => 60000,
            'routes' => [
                'api' => '/api/marketplace-sales-plan/plan',
                'export' => '/api/marketplace-sales-plan/plan/export',
                'listings' => '/api/marketplace-sales-plan/plan/listings',
                'fill' => '/api/marketplace-sales-plan/plan/fill',
                'import' => '/api/marketplace-sales-plan/plan/import',
                'apply' => '/api/marketplace-sales-plan/plan/import/apply',
            ],
        ], $props);
    }

    public function testReadOnlyMemberGetsIslandWithoutWrite(): void
    {
        $client = $this->client();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Только чтение маркетплейсов', [Module::MARKETPLACE->value => AccessLevel::READ->value]);
        $reader = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('sales-plan-shell-reader@example.test')->withRoles(['ROLE_COMPANY_USER'])->build();
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($reader)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole($role)->build();
        foreach ([$role, $reader, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($reader);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        $crawler = $client->request('GET', self::PLAN_URL);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->props($crawler, 'marketplace-sales-plan-plan')['canWrite']);
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = static::createClient();
        foreach ([self::REPORT_URL, self::PLAN_URL] as $url) {
            $client->request('GET', $url);
            self::assertResponseRedirects();
        }
    }

    private static function assertMenuItemActive(Crawler $crawler): void
    {
        self::assertCount(1, $crawler->filter('a.dropdown-item.active[href="/marketplace/sales-plan"]'), 'пункт «План-Факт» подсвечен');
        self::assertCount(0, $crawler->filter('a.dropdown-item.active[href="/marketplace"]'), '«Начисления» не подсвечены');
    }

    /**
     * @return array<string, mixed>
     */
    private function props(Crawler $crawler, string $island): array
    {
        $props = json_decode((string) $crawler->filter(sprintf('[data-island="%s"]', $island))->attr('data-props'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($props);

        return $props;
    }

    private function client(): KernelBrowser
    {
        $client = static::createClient();
        $owner = UserBuilder::aUser()->withEmail('sales-plan-shell@example.test')->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist(CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build());
        $em->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        return $client;
    }
}
