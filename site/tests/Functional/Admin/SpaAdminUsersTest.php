<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Billing\Enum\TariffCode;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\User;
use App\Tests\Builders\Billing\TariffBuilder;
use App\Tests\Support\Spa\SpaWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpKernel\Profiler\Profile;

final class SpaAdminUsersTest extends SpaWebTestCase
{
    private const ORIGIN = 'https://admin.vashfindir.ru';
    private const PREFIX = self::ORIGIN.'/api/admin/v1/';
    private const MISSING = '0192f0a0-0000-7000-8000-00000000dead';

    #[DataProvider('endpoints')]
    public function testEndpointsRequireAnAdminSession(string $method, string $path): void
    {
        $client = static::createClient();
        $ordinary = $this->user(['ROLE_COMPANY_OWNER']);

        $client->request($method, self::PREFIX.$path, server: ['HTTP_ORIGIN' => self::ORIGIN]);
        $this->assertProblem($client, 401, 'unauthenticated');

        $client->loginUser($ordinary, 'spa_admin');
        $client->request($method, self::PREFIX.$path, server: ['HTTP_ORIGIN' => self::ORIGIN]);
        $this->assertProblem($client, 403, 'access_denied');
    }

    /** @return iterable<string, array{string, string}> */
    public static function endpoints(): iterable
    {
        yield 'list' => ['GET', 'users'];
        yield 'card' => ['GET', 'users/'.self::MISSING];
        yield 'role' => ['PUT', 'users/'.self::MISSING.'/role'];
        yield 'ai' => ['PUT', 'companies/'.self::MISSING.'/ai-access'];
        yield 'account' => ['POST', 'users'];
    }

    public function testSearchTabsCountsAndPagination(): void
    {
        $client = static::createClient();
        $admin = $this->user(['ROLE_ADMIN']);
        $owner = $this->namedUser('vf-users-needle-owner', ['ROLE_ADMIN']);
        $employee = $this->namedUser('vf-users-needle-employee');
        $unassigned = $this->namedUser('vf-users-needle-none');
        $cabinet = $this->company($owner, 'Шариковая фабрика');
        $cabinet->setInn('770827423589');
        $this->em()->persist(new CompanyMember(Uuid::uuid7()->toString(), $cabinet, $employee, CompanyMember::ROLE_OPERATOR));
        $disabled = new CompanyMember(Uuid::uuid7()->toString(), $cabinet, $unassigned, CompanyMember::ROLE_OPERATOR);
        $disabled->disable();
        $this->em()->persist($disabled);
        $this->em()->flush();
        $this->em()->getConnection()->update('"user"', [
            'created_at' => (new \DateTimeImmutable('-8 days'))->format('Y-m-d H:i:s'),
        ], ['id' => $unassigned->getId()]);
        $this->login($client, $admin, 'admin');

        foreach (['ШАРИКОВАЯ', '770827423589'] as $search) {
            $this->get($client, 'users?q='.rawurlencode($search), 'admin');
            self::assertResponseIsSuccessful();
            $result = $this->body($client);
            self::assertEqualsCanonicalizing([$owner->getId(), $employee->getId()], array_column($result['data'], 'id'));
            self::assertSame(['all' => 2, 'owner' => 1, 'user' => 1, 'none' => 0, 'admin' => 1], $result['counts']);
        }

        $targets = ['owner' => $owner, 'user' => $employee, 'none' => $unassigned, 'admin' => $owner];
        foreach ($targets as $tab => $target) {
            $this->get($client, 'users?q=vf-users-needle&tab='.$tab, 'admin');
            self::assertResponseIsSuccessful();
            $result = $this->body($client);
            self::assertSame([$target->getId()], array_column($result['data'], 'id'));
            self::assertSame(['all' => 3, 'owner' => 1, 'user' => 1, 'none' => 1, 'admin' => 1], $result['counts']);
            self::assertGreaterThanOrEqual(4, $result['summary']['total']);
            self::assertGreaterThanOrEqual(3, $result['summary']['new_7d']);
        }

        $this->get($client, 'users?q=vf-users-needle&perPage=1&page=2&new=1', 'admin');
        self::assertResponseIsSuccessful();
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['total' => 2, 'page' => 2, 'per_page' => 1, 'pages' => 2], $this->body($client)['meta']);
        self::assertCount(1, $this->body($client)['data']);
        self::assertTrue($this->body($client)['data'][0]['is_new']);
        self::assertSame(0, $this->body($client)['counts']['none']);

        $this->get($client, 'users?q=missing-vf-users-needle', 'admin');
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->body($client)['data']);

        foreach (['tab=other', 'q=x', 'q='.str_repeat('x', 101), 'page=0', 'perPage=101', 'new=other', 'q[]=foo'] as $invalid) {
            $this->get($client, 'users?'.$invalid, 'admin');
            $this->assertProblem($client, 422, 'validation_failed');
        }
    }

    public function testCabinetAggregatesAndQueryCount(): void
    {
        $client = static::createClient();
        $admin = $this->user(['ROLE_ADMIN']);
        $none = $this->namedUser('vf-qcount-none');
        $single = $this->namedUser('vf-qcount-single');
        $many = $this->namedUser('vf-qcount-many');
        $one = $this->company($single, 'Один кабинет');
        $first = $this->company($many, 'Альфа');
        $second = $this->company($many, 'Бета');
        $third = $this->company($many, 'Гамма');
        $this->em()->persist(new CompanyMember(Uuid::uuid7()->toString(), $first, $many, CompanyMember::ROLE_OWNER));
        foreach ([$one, $first, $second] as $company) {
            $this->em()->getConnection()->insert('ai_company_access', [
                'id' => Uuid::uuid7()->toString(),
                'company_id' => $company->getId(),
                'enabled_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'enabled_by_user_id' => $admin->getId(),
                'monthly_limit_rub' => '75.00',
                'lookback_days' => 30,
            ]);
        }
        $db = $this->em()->getConnection();
        $tariff = $db->fetchOne('SELECT id FROM billing_tariffs WHERE code = ?', [TariffCode::BASE->value]);
        if (!\is_string($tariff)) {
            $fixture = TariffBuilder::aTariff()->withCode(TariffCode::BASE, 'База')->build();
            $this->em()->persist($fixture);
            $this->em()->flush();
            $tariff = $fixture->getId();
        }
        foreach ([[$one, null], [$first, null], [$second, '-2 days'], [$third, '-10 days']] as [$company, $paidUntil]) {
            $db->insert('billing_company_subscriptions', [
                'id' => Uuid::uuid7()->toString(),
                'company_id' => $company->getId(),
                'tariff_id' => $tariff,
                'paid_until' => null === $paidUntil ? null : (new \DateTimeImmutable($paidUntil))->format('Y-m-d'),
                'paid_from' => (new \DateTimeImmutable('-45 days'))->format('Y-m-d'),
                'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'updated_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ]);
        }
        $this->em()->flush();
        $this->login($client, $admin, 'admin');

        $smallPageQueries = $this->queryCount($client, 'users?q=vf-qcount-single');
        self::assertSame(10, $smallPageQueries);
        self::assertSame($smallPageQueries, $this->queryCount($client, 'users?q=vf-qcount-'));
        $rows = array_column($this->body($client)['data'], null, 'id');
        self::assertSame(0, $rows[$none->getId()]['cabinets_total']);
        self::assertSame(['state' => 'off', 'on' => 0, 'total' => 0], $rows[$none->getId()]['ai_summary']);
        self::assertSame('none', $rows[$none->getId()]['tariff_summary']['status']);
        self::assertSame(1, $rows[$single->getId()]['cabinets_total']);
        self::assertSame(['state' => 'service_off', 'on' => 1, 'total' => 1], $rows[$single->getId()]['ai_summary']);
        self::assertSame('active', $rows[$single->getId()]['tariff_summary']['status']);
        self::assertSame(3, $rows[$many->getId()]['cabinets_total']);
        self::assertSame(['state' => 'service_off', 'on' => 2, 'total' => 3], $rows[$many->getId()]['ai_summary']);
        self::assertSame(['status' => 'read_only', 'label' => 'Только чтение · 1 из 3'], $rows[$many->getId()]['tariff_summary']);
        self::assertSame($first->getId(), $rows[$many->getId()]['first_cabinet']['id']);

        $this->get($client, 'users/'.$many->getId(), 'admin');
        self::assertResponseIsSuccessful();
        $card = $this->body($client);
        self::assertFalse($card['can_change_role']);
        self::assertCount(3, $card['cabinets']);
        self::assertSame('grace', $card['cabinets'][1]['tariff']['status']);
        self::assertSame(
            'Льготный период · до '.(new \DateTimeImmutable('+3 days'))->format('d.m.Y'),
            $card['cabinets'][1]['tariff']['label'],
        );
        self::assertSame('https://app.vashfindir.ru/admin/billing/companies/'.$first->getId(), $card['cabinets'][0]['links']['billing']);
        self::assertSame('https://app.vashfindir.ru/admin/ai/companies/'.$first->getId(), $card['cabinets'][0]['links']['ai']);

        $this->get($client, 'users/'.self::MISSING, 'admin');
        $this->assertProblem($client, 404, 'not_found');
    }

    public function testRoleAndSessionPermissions(): void
    {
        $client = static::createClient();
        $admin = $this->user(['ROLE_ADMIN']);
        $super = $this->user(['ROLE_SUPER_ADMIN']);
        $otherSuper = $this->user(['ROLE_SUPER_ADMIN']);
        $target = $this->user(['ROLE_COMPANY_USER']);
        $path = 'users/'.$target->getId().'/role';
        $tokens = $this->login($client, $admin, 'admin');
        $this->get($client, 'session', 'admin');
        self::assertSame(['admin' => true, 'super_admin' => false], $this->body($client)['access']);
        $this->mutate($client, 'PUT', $path, ['role' => 'ROLE_ADMIN'], $tokens['user_role']);
        $this->assertProblem($client, 403, 'access_denied');

        $tokens = $this->login($client, $super, 'admin');
        $this->get($client, 'session', 'admin');
        self::assertSame(['admin' => true, 'super_admin' => true], $this->body($client)['access']);
        $this->assertMutationGuards($client, 'PUT', $path, ['role' => 'ROLE_ADMIN'], $tokens);
        foreach ([$super, $otherSuper] as $protected) {
            $this->mutate($client, 'PUT', 'users/'.$protected->getId().'/role', ['role' => null], $tokens['user_role']);
            $this->assertProblem($client, 403, 'access_denied');
        }
        $this->mutate($client, 'PUT', 'users/'.self::MISSING.'/role', ['role' => null], $tokens['user_role']);
        $this->assertProblem($client, 404, 'not_found');
        foreach ([[], ['role' => 'ROLE_SUPER_ADMIN'], ['role' => 123]] as $invalid) {
            $this->mutate($client, 'PUT', $path, $invalid, $tokens['user_role']);
            $this->assertProblem($client, 422, 'validation_failed');
        }
        $this->mutate($client, 'PUT', $path, ['role' => 'ROLE_ADMIN'], $tokens['user_role']);
        self::assertResponseIsSuccessful();
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $this->body($client)['roles']);
        self::assertTrue($this->body($client)['can_change_role']);
        $this->get($client, 'users/'.$target->getId(), 'admin');
        self::assertSame(['ROLE_ADMIN', 'ROLE_USER'], $this->body($client)['roles']);

        $this->mutate($client, 'PUT', $path, ['role' => null], $tokens['user_role']);
        self::assertResponseIsSuccessful();
        self::assertSame(['ROLE_USER'], $this->body($client)['roles']);
        $this->get($client, 'users/'.$target->getId(), 'admin');
        self::assertSame(['ROLE_USER'], $this->body($client)['roles']);
    }

    public function testAiAccessValidationAndIdempotence(): void
    {
        $client = static::createClient();
        $admin = $this->user(['ROLE_ADMIN']);
        $cabinet = $this->company($this->user(), 'Кабинет ИИ');
        $tokens = $this->login($client, $admin, 'admin');
        $path = 'companies/'.$cabinet->getId().'/ai-access';
        $this->assertMutationGuards($client, 'PUT', $path, ['enabled' => true], $tokens);
        $this->mutate($client, 'PUT', 'companies/'.self::MISSING.'/ai-access', ['enabled' => true], $tokens['ai_access']);
        $this->assertProblem($client, 404, 'not_found');
        $this->mutate($client, 'PUT', $path, ['enabled' => 'true'], $tokens['ai_access']);
        $this->assertProblem($client, 422, 'validation_failed');

        $this->mutate($client, 'PUT', $path, ['enabled' => true], $tokens['ai_access']);
        self::assertResponseIsSuccessful();
        self::assertSame(['company_id' => $cabinet->getId(), 'ai' => ['state' => 'service_off']], $this->body($client));
        $db = $this->em()->getConnection();
        $db->update('ai_company_access', ['monthly_limit_rub' => '75.00', 'lookback_days' => 30], ['company_id' => $cabinet->getId()]);
        $this->mutate($client, 'PUT', $path, ['enabled' => true], $tokens['ai_access']);
        self::assertResponseIsSuccessful();
        self::assertSame('75.00', $db->fetchOne('SELECT monthly_limit_rub FROM ai_company_access WHERE company_id = ?', [$cabinet->getId()]));

        $this->mutate($client, 'PUT', $path, ['enabled' => false], $tokens['ai_access']);
        self::assertResponseIsSuccessful();
        self::assertSame(['state' => 'off'], $this->body($client)['ai']);
    }

    public function testModuleSelectionIsExplicitAndValidated(): void
    {
        $client = static::createClient();
        $tokens = $this->login($client, $this->user(['ROLE_ADMIN']), 'admin');
        $payload = ['email' => 'modules@example.test', 'password' => 'temporary-pass', 'companyName' => 'Новая компания', 'businessProfile' => 'UNIVERSAL'];
        $this->mutate($client, 'POST', 'users', $payload + ['modules' => ['unknown']], $tokens['account_create']);
        $this->assertProblem($client, 422, 'validation_failed');
        $this->mutate($client, 'POST', 'users', $payload + ['modules' => []], $tokens['account_create']);
        self::assertResponseStatusCodeSame(201);
        $id = $this->body($client)['cabinets'][0]['id'];
        self::assertSame(5, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM company_disabled_modules WHERE company_id = ?', [$id]));
    }

    public function testCreateAccountValidatesAndRejectsDuplicate(): void
    {
        $client = static::createClient();
        $tokens = $this->login($client, $this->user(['ROLE_ADMIN']), 'admin');
        $payload = ['email' => 'new-vf-admin-user@example.test', 'password' => 'temporary-pass', 'companyName' => 'Новая компания', 'businessProfile' => 'UNIVERSAL'];
        $this->assertMutationGuards($client, 'POST', 'users', $payload, $tokens);
        $this->mutate($client, 'POST', 'users', ['email' => 'invalid', 'password' => 'x', 'companyName' => 'example.com', 'businessProfile' => 'unknown'], $tokens['account_create']);
        $this->assertProblem($client, 422, 'validation_failed');
        self::assertEqualsCanonicalizing(['email', 'password', 'companyName', 'businessProfile'], array_keys($this->body($client)['error']['fields']));

        $this->mutate($client, 'POST', 'users', $payload, $tokens['account_create']);
        self::assertResponseStatusCodeSame(201);
        $account = $this->body($client);
        self::assertSame($payload['email'], $account['email']);
        self::assertSame($payload['companyName'], $account['cabinets'][0]['name']);
        self::assertTrue($account['cabinets'][0]['owner']);
        self::assertSame(0, $this->em()->getConnection()->fetchOne('SELECT count(*) FROM company_disabled_modules WHERE company_id = ?', [$account['cabinets'][0]['id']]));
        self::assertSame('UNIVERSAL', $this->em()->getConnection()->fetchOne('SELECT business_profile FROM companies WHERE id = ?', [$account['cabinets'][0]['id']]));

        $this->mutate($client, 'POST', 'users', $payload, $tokens['account_create']);
        $this->assertProblem($client, 422, 'validation_failed');
        self::assertArrayHasKey('email', $this->body($client)['error']['fields']);
    }

    /** @param list<string> $roles */
    private function namedUser(string $emailLocalPart, array $roles = []): User
    {
        $user = $this->user($roles)->setEmail($emailLocalPart.'@example.test');
        $this->em()->flush();

        return $user;
    }

    private function queryCount(KernelBrowser $client, string $path): int
    {
        $client->enableProfiler();
        $this->get($client, $path, 'admin');
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /**
     * @param array<string, scalar|list<string>|null> $payload
     * @param array<string, string>                   $tokens
     */
    private function assertMutationGuards(KernelBrowser $client, string $method, string $path, array $payload, array $tokens): void
    {
        $this->mutate($client, $method, $path, $payload, $tokens['login']);
        $this->assertProblem($client, 403, 'csrf_invalid');
        $this->mutate($client, $method, $path, $payload, $tokens['login'], 'https://account.vashfindir.ru');
        $this->assertProblem($client, 403, 'origin_invalid');
    }

    private function assertProblem(KernelBrowser $client, int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertSame($code, $this->body($client)['error']['code']);
    }

    /** @param array<string, scalar|list<string>|null> $payload */
    private function mutate(KernelBrowser $client, string $method, string $path, array $payload, string $token, string $origin = self::ORIGIN): void
    {
        $client->jsonRequest($method, self::PREFIX.$path, $payload, ['HTTP_ORIGIN' => $origin, 'HTTP_X_CSRF_TOKEN' => $token]);
    }
}
