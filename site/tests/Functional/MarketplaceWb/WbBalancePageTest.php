<?php

declare(strict_types=1);

namespace App\Tests\Functional\MarketplaceWb;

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

final class WbBalancePageTest extends WebTestCaseBase
{
    private const URL = '/marketplace/wb/balance';
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000997';
    private const OTHER_ID = '11111111-1111-1111-1111-000000000998';

    public function testShowsOwnLatestBalanceAndHistory(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow'));
        $this->snapshot(self::COMPANY_ID, $today->modify('-1 day'), 1000, 500, revision: 2);
        $this->snapshot(self::COMPANY_ID, $today, 12345.67, 2000);
        $this->snapshot(self::OTHER_ID, $today, 99999, 1);
        // старая ревизия дня — не действующая запись
        $this->fact(self::COMPANY_ID, $today->modify('-1 day'), 1, 1, self::payload($today->modify('-1 day'), 777, 1));

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $crawler = $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-wb-cabinet]'), 'чужая компания не видна');
        self::assertMatchesRegularExpression('/12\s345,67/u', $crawler->filter('[data-wb-current]')->text());
        self::assertMatchesRegularExpression('/2\s000,00/u', $crawler->filter('[data-wb-withdraw]')->text());
        self::assertCount(2, $crawler->filter('[data-wb-snapshot]'));
        self::assertMatchesRegularExpression('/1\s000,00/u', $crawler->filter('[data-wb-snapshot]')->eq(1)->text());
        self::assertStringNotContainsString('777', $crawler->filter('[data-wb-cabinet]')->text());
        self::assertDoesNotMatchRegularExpression('/99\s999/u', $crawler->filter('body')->text());
    }

    public function testNegativeBalanceIsSellerDebt(): void
    {
        $client = static::createClient();
        $owner = $this->seed();
        $this->snapshot(self::COMPANY_ID, new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')), -150.5, 0);

        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $crawler = $client->request('GET', self::URL);

        self::assertStringContainsString('Вы должны WB', $crawler->filter('[data-wb-cabinet] dt')->first()->text());
        self::assertStringContainsString('150,50', $crawler->filter('[data-wb-current]')->text());
    }

    public function testEmptyState(): void
    {
        $client = static::createClient();
        $client->loginUser($this->seed());
        $this->setClientSessionValue($client, 'active_company_id', self::COMPANY_ID);
        $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.card-body', 'Снимков баланса WB пока нет');
    }

    public function testMemberWithoutMarketplaceAccessIsForbidden(): void
    {
        $client = static::createClient();
        $this->seed();
        $company = $this->em()->find(Company::class, self::COMPANY_ID);
        self::assertInstanceOf(Company::class, $company);
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Только финансы', [Module::FINANCE->value => AccessLevel::READ->value]);
        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('wbb-finance@example.test')->withRoles(['ROLE_COMPANY_USER'])->build();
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

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $client = static::createClient();
        $client->request('GET', self::URL);

        self::assertResponseRedirects();
    }

    private function seed(): User
    {
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('wbb@example.test')->build();
        $other = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail('wbb-other@example.test')->build();
        $em = $this->em();
        $em->persist($owner);
        $em->persist($other);
        $em->persist(CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build());
        $em->persist(CompanyBuilder::aCompany()->withId(self::OTHER_ID)->withOwner($other)->build());
        $em->flush();

        return $owner;
    }

    private function snapshot(string $company, \DateTimeImmutable $date, float|int $current, float|int $withdraw, int $revision = 1): void
    {
        $this->db()->insert('sf_period', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'connection_ref' => 'cab-'.substr($company, -3),
            'resource_type' => 'wb.finance.balance', 'period_key' => $date->format('Y-m-d'), 'current_revision' => $revision, 'fact_count' => 1, 'updated_at' => '2026-12-19 10:00:00']);
        $this->fact($company, $date, $revision, $revision, self::payload($date, $current, $withdraw));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function fact(string $company, \DateTimeImmutable $date, int $first, int $last, array $payload): void
    {
        $json = json_encode($payload, \JSON_THROW_ON_ERROR);
        $this->db()->insert('sf_fact', ['id' => Uuid::uuid7()->toString(), 'company_id' => $company, 'connection_ref' => 'cab-'.substr($company, -3),
            'resource_type' => 'wb.finance.balance', 'period_key' => $date->format('Y-m-d'), 'source_key' => 'wb:finance-balance',
            'payload_hash' => hash('sha256', $json), 'payload' => $json, 'first_revision' => $first, 'last_seen_revision' => $last, 'created_at' => '2026-12-19 10:00:00']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function payload(\DateTimeImmutable $date, float|int $current, float|int $withdraw): array
    {
        return ['schema' => 'wb-balance-v1', 'fetched_at' => $date->setTime(18, 0)->format(\DATE_ATOM),
            'balance' => ['currency' => 'RUB', 'current' => $current, 'for_withdraw' => $withdraw]];
    }

    private function db(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
