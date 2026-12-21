<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceOzon;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final class OzonPayoutsPageTest extends WebTestCaseBase
{
    private const URL = '/marketplace/ozon/payouts';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000995';
    private const OTHER_ID = '11111111-1111-1111-1111-000000000996';

    public function testShowsOwnDebtAndPayouts(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $yesterday = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->modify('-1 day');
        $this->day(self::COMPANY_ID, $yesterday->modify('-1 day'), 1000, 0, 1000, revision: 2);
        $this->day(self::COMPANY_ID, $yesterday, 0, 12345.67, 0);
        $this->day(self::OTHER_ID, $yesterday, 0, 99999, 0);
        // старая ревизия дня — не действующая запись
        $this->fact(self::COMPANY_ID, $yesterday->modify('-1 day'), 1, 1, self::payload(5, 5, 777));

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $crawler = $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-ozon-cabinet]', 'чужой кабинет не виден');
        self::assertMatchesRegularExpression('/12\s345,67/u', $crawler->filter('[data-ozon-debt]')->text());
        $rows = $crawler->filter('[data-ozon-cabinet] tbody tr')->each(static fn ($r): string => $r->text());
        self::assertCount(1, $rows);
        self::assertStringContainsString($yesterday->modify('-1 day')->format('d.m.Y'), $rows[0]);
        self::assertMatchesRegularExpression('/1\s000,00/u', $rows[0], 'сумма текущей ревизии, не 777');
        self::assertStringContainsString($yesterday->modify('-1 day')->format('d.m.Y'), $crawler->filter('[data-ozon-last]')->text());
        self::assertSelectorTextContains('[data-ozon-expected]', '—', 'одна выплата — прогноза нет');
        self::assertSelectorNotExists('[data-ozon-broken]');
        self::assertSelectorTextContains('.dropdown-item.active', 'Выплаты Ozon');
    }

    public function testBalanceOnSelectedDate(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $yesterday = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->modify('-1 day');
        $date = $yesterday->modify('-1 day');
        $this->day(self::COMPANY_ID, $date->modify('-1 day'), 1000, 0, 1000);
        $this->day(self::COMPANY_ID, $date, 0, 777.5, 0);
        $this->day(self::COMPANY_ID, $yesterday, 777.5, 0, 777.5); // после выбранной даты
        $this->day(self::OTHER_ID, $date, 0, 99999, 0);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $crawler = $client->request('GET', self::URL.'?date='.$date->format('Y-m-d'));

        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-ozon-cabinet]', 'чужой кабинет не виден');
        self::assertSame($date->format('Y-m-d'), $crawler->filter('input[name="date"]')->attr('value'));
        self::assertStringContainsString($date->format('d.m.Y'), $crawler->filter('[data-ozon-cabinet] dt')->first()->text());
        self::assertMatchesRegularExpression('/777,50/u', $crawler->filter('[data-ozon-debt]')->text());
        self::assertStringContainsString($date->modify('-1 day')->format('d.m.Y'), $crawler->filter('[data-ozon-last]')->text(), 'выплата после даты не последняя');
        self::assertSelectorCount(1, '[data-ozon-cabinet] tbody tr');
    }

    public function testDateWithoutLoadedDataShowsLoadedRange(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $yesterday = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->modify('-1 day');
        $this->day(self::COMPANY_ID, $yesterday->modify('-3 days'), 0, 100, 0);
        $this->day(self::COMPANY_ID, $yesterday, 100, 4242, 0);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        foreach ([$yesterday->modify('-1 day'), $yesterday->modify('+2 days')] as $date) {
            $crawler = $client->request('GET', self::URL.'?date='.$date->format('Y-m-d'));

            self::assertResponseIsSuccessful();
            self::assertSelectorNotExists('[data-ozon-debt]');
            $text = $crawler->filter('[data-ozon-no-data]')->text();
            self::assertStringContainsString($date->format('d.m.Y'), $text);
            self::assertStringContainsString($yesterday->modify('-3 days')->format('d.m.Y'), $text, 'с какого дня есть данные');
            self::assertStringContainsString($yesterday->format('d.m.Y'), $text, 'по какой день есть данные');
            self::assertSame(self::URL.'?date='.$yesterday->format('Y-m-d'), $crawler->filter('[data-ozon-last-loaded]')->attr('href'));
            self::assertDoesNotMatchRegularExpression('/4\s242/u', $crawler->filter('[data-ozon-cabinet]')->text(), 'соседний день не подставляется');
        }
    }

    public function testInvalidDateIsUnprocessable(): void
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);

        foreach (['2026-02-30', 'вчера', '2026-1-5'] as $value) {
            $client->request('GET', self::URL, ['date' => $value]);

            self::assertResponseStatusCodeSame(422);
            self::assertSelectorTextContains('[data-ozon-date-error]', 'ГГГГ-ММ-ДД');
            self::assertSelectorNotExists('[data-ozon-cabinet]');
        }
    }

    public function testBrokenContinuityHidesAmounts(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $yesterday = (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->modify('-1 day');
        $this->day(self::COMPANY_ID, $yesterday->modify('-1 day'), 0, 100, 0);
        $this->day(self::COMPANY_ID, $yesterday, 90, 4242, 0);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $crawler = $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-ozon-broken]');
        self::assertSelectorNotExists('[data-ozon-debt]');
        self::assertDoesNotMatchRegularExpression('/4\s242/u', $crawler->filter('[data-ozon-cabinet]')->text(), 'недостоверная сумма не показана');
    }

    public function testMemberWithoutMarketplaceAccessIsForbidden(): void
    {
        $client = static::createClient();
        $this->seed();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Только финансы', [Module::FINANCE->value => AccessLevel::READ->value]);
        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('ozp-finance@example.test')->withRoles(['ROLE_COMPANY_USER'])->build();
        $member = CompanyMemberBuilder::aMember()->withCompany($company)->withUser($user)->withRole(CompanyMember::ROLE_OPERATOR)->withAccessRole($role)->build();
        foreach ([$role, $user, $member] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(403);
    }

    public function testEmptyState(): void
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('section.card', 'Данных о балансе Ozon пока нет');
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', self::URL);

        self::assertResponseRedirects();
    }

    private function seed(): User
    {
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('ozp@example.test')->build();
        $other = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('ozp-other@example.test')->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist($other);
        $em->persist(CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build());
        $em->persist(CompanyBuilder::aCompany()->withId(self::OTHER_ID)->withOwner($other)->build());
        $em->flush();

        return $owner;
    }

    private function day(string $company, \DateTimeImmutable $date, float|int $opening, float|int $closing, float|int $paid, int $revision = 1): void
    {
        $this->db()->insert('sf_period', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'connection_ref' => 'cab-'.substr($company, -3),
            'resource_type' => 'ozon.finance.balance', 'period_key' => $date->format('Y-m-d'), 'current_revision' => $revision, 'fact_count' => 1, 'updated_at' => '2026-12-19 10:00:00']);
        $this->fact($company, $date, $revision, $revision, self::payload($opening, $closing, $paid));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fact(string $company, \DateTimeImmutable $date, int $first, int $last, array $payload): void
    {
        $json = json_encode($payload, \JSON_THROW_ON_ERROR);
        $this->db()->insert('sf_fact', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'connection_ref' => 'cab-'.substr($company, -3),
            'resource_type' => 'ozon.finance.balance', 'period_key' => $date->format('Y-m-d'), 'source_key' => 'ozon:finance-balance',
            'payload_hash' => hash('sha256', $json), 'payload' => $json, 'first_revision' => $first, 'last_seen_revision' => $last, 'created_at' => '2026-12-19 10:00:00']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(float|int $opening, float|int $closing, float|int $paid): array
    {
        return ['total' => [
            'opening_balance' => ['currency_code' => 'RUB', 'value' => $opening],
            'closing_balance' => ['currency_code' => 'RUB', 'value' => $closing],
            'payments' => 0 == $paid ? [] : [['currency_code' => 'RUB', 'value' => $paid]],
        ]];
    }

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
