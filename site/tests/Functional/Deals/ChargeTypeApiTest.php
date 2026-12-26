<?php

declare(strict_types=1);

namespace App\Tests\Functional\Deals;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\User;
use App\Company\Facade\CompanyModules;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Deals\Entity\ChargeType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Deals\ChargeTypeBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Справочник «Типы расходов» для React-острова: список и включение/отключение.
 */
final class ChargeTypeApiTest extends WebTestCaseBase
{
    private const URL = '/api/deals/charge-types';

    public function testListIsSortedFilteredAndHidesForeignTypes(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9541);
        [, $foreign] = $this->seedCompany(9542);
        $packing = $this->chargeType($company, 1, 'Упаковка');
        $this->chargeType($company, 2, 'Доставка', active: false);
        $foreignType = $this->chargeType($foreign, 3, 'Аренда');
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', '/deals/charge-types/'.$foreignType->getId().'/edit');
        self::assertResponseStatusCodeSame(404);
        foreach (['new', $packing->getId().'/edit'] as $path) {
            $client->request('GET', '/deals/charge-types/'.$path);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-island="charge-type-form"]');
        }
        $this->assertSame(0, $this->getJson($client, self::URL.'?kind=goods')['total']);
        $match = $this->getJson($client, self::URL.'?kind=service&q=code-1');
        self::assertSame(1, $match['total']);
        self::assertSame(['active' => 1, 'inactive' => 1], $this->getJson($client, self::URL.'?isActive=1')['counts']);
        $all = $this->getJson($client, self::URL);
        self::assertSame(['Доставка', 'Упаковка'], array_column($all['items'], 'name'));
        self::assertSame(['id' => $packing->getId(), 'code' => 'CODE-1', 'name' => 'Упаковка', 'is_active' => true, 'kind' => 'service'], $all['items'][1]);
        self::assertSame([2, 1, 20], [$all['total'], $all['page'], $all['limit']]);

        self::assertSame(['Упаковка'], array_column($this->getJson($client, self::URL.'?isActive=1')['items'], 'name'));
        self::assertSame(['Доставка'], array_column($this->getJson($client, self::URL.'?isActive=0')['items'], 'name'));
        self::assertSame(2, $this->getJson($client, self::URL.'?isActive=')['total']);
    }

    public function testPagesDoNotOverlapAndPageBeyondEndIsEmpty(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9543);
        foreach ([1, 2, 3] as $number) {
            $this->chargeType($company, $number, 'Одинаковое название');
        }
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $ids = [];
        foreach ([1, 2] as $page) {
            $ids = [...$ids, ...array_column($this->getJson($client, self::URL.'?limit=2&page='.$page)['items'], 'id')];
        }
        self::assertCount(3, array_unique($ids));

        $beyond = $this->getJson($client, self::URL.'?limit=2&page=9');
        self::assertSame([[], 3], [$beyond['items'], $beyond['total']]);
    }

    #[DataProvider('invalidQueries')]
    public function testInvalidQueryIsRejected(string $query, string $field): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9544);
        $this->em()->flush();
        $this->login($client, $owner, $company);

        $client->request('GET', self::URL.$query);

        self::assertResponseStatusCodeSame(422);
        $error = $this->error($client);
        self::assertSame('validation_failed', $error['code']);
        self::assertArrayHasKey($field, $error['fields']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidQueries(): iterable
    {
        yield 'статус' => ['?isActive=maybe', 'isActive'];
        yield 'нулевая страница' => ['?page=0', 'page'];
        yield 'страница вне int' => ['?page=1000000000000000000', 'page'];
        yield 'слишком большая страница' => ['?limit=201', 'limit'];
    }

    public function testActivityIsSetExplicitlyAndRepeatKeepsResult(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9545);
        $id = (string) $this->chargeType($company, 1, 'Доставка')->getId();
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $token = $this->pageProps($client)['csrfToken'];

        // Тип уже активен: повтор не сдвигает дату изменения, настоящее изменение — сдвигает.
        $this->setActive($client, $id, ['active' => true], $token);
        self::assertResponseStatusCodeSame(204);
        self::assertSame('2024-02-01', $this->updatedOn($id));

        foreach ([false, false, true] as $active) {
            $this->setActive($client, $id, ['active' => $active], $token);
            self::assertResponseStatusCodeSame(204);
            self::assertSame($active, $this->isActive($id));
        }
        self::assertNotSame('2024-02-01', $this->updatedOn($id));
    }

    public function testActivityRequestIsRejected(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9546);
        [, $foreign] = $this->seedCompany(9547);
        $id = (string) $this->chargeType($company, 1, 'Доставка')->getId();
        $foreignId = (string) $this->chargeType($foreign, 2, 'Чужой тип')->getId();
        $this->em()->flush();
        $this->login($client, $owner, $company);
        $token = $this->pageProps($client)['csrfToken'];

        $this->setActive($client, $id, ['active' => false], 'wrong');
        self::assertResponseStatusCodeSame(403);
        self::assertSame('invalid_csrf', $this->error($client)['code']);

        $this->setActive($client, $id, [], $token);
        self::assertResponseStatusCodeSame(422);

        $this->setActive($client, $foreignId, ['active' => false], $token);
        self::assertResponseStatusCodeSame(404);

        self::assertTrue($this->isActive($id));
        self::assertTrue($this->isActive($foreignId));
    }

    public function testReadOnlyMemberSeesListButCannotChangeActivity(): void
    {
        $client = static::createClient();
        [, $company] = $this->seedCompany(9548);
        $id = (string) $this->chargeType($company, 1, 'Доставка')->getId();
        $member = UserBuilder::aUser()->withIndex(9549)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole('77777777-7777-4777-8777-777777779548', 'Чтение сделок', [Module::DEALS->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()
            ->withCompany($company)
            ->withUser($member)
            ->withRole(CompanyMember::ROLE_OPERATOR)
            ->withStatus(CompanyMember::STATUS_ACTIVE)
            ->withAccessRole($role)
            ->build());
        $this->em()->flush();
        $this->login($client, $member, $company);

        self::assertSame(1, $this->getJson($client, self::URL)['total']);
        $props = $this->pageProps($client);
        self::assertFalse($props['canWrite']);
        foreach (['new', $id.'/edit'] as $path) {
            $client->request('GET', '/deals/charge-types/'.$path);
            self::assertResponseStatusCodeSame(403);
        }

        $this->setActive($client, $id, ['active' => false], $props['csrfToken']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame('access_denied', $this->error($client)['code']);
        self::assertTrue($this->isActive($id));
    }

    public function testDisabledModuleIsDenied(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompany(9550);
        $this->em()->flush();
        static::getContainer()->get(CompanyModules::class)->replace((string) $company->getId(), ['deals'], (string) $owner->getId());
        $this->login($client, $owner, $company);

        $client->request('GET', self::URL);

        self::assertResponseStatusCodeSame(403);
    }

    /** @param array<string, mixed> $body */
    private function setActive(KernelBrowser $client, string $id, array $body, string $token): void
    {
        $client->jsonRequest('POST', self::URL.'/'.$id.'/active', $body, ['HTTP_X_CSRF_TOKEN' => $token]);
    }

    private function isActive(string $id): bool
    {
        $this->em()->clear();

        return $this->em()->getRepository(ChargeType::class)->find($id)?->isActive() ?? self::fail('Тип расходов исчез.');
    }

    private function updatedOn(string $id): string
    {
        $this->em()->clear();

        return $this->em()->getRepository(ChargeType::class)->find($id)?->getUpdatedAt()->format('Y-m-d') ?? self::fail('Тип расходов исчез.');
    }

    /** @return array{canWrite: bool, csrfToken: string} */
    private function pageProps(KernelBrowser $client): array
    {
        $props = $client->request('GET', '/deals/charge-types')->filter('[data-island="charge-types"]')->attr('data-props');
        self::assertResponseIsSuccessful();

        return json_decode((string) $props, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array{0: User, 1: Company} */
    private function seedCompany(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);

        return [$owner, $company];
    }

    private function chargeType(Company $company, int $number, string $name, bool $active = true): ChargeType
    {
        $builder = ChargeTypeBuilder::aChargeType()
            ->withId(sprintf('4954%04d-0000-4000-8000-000000000001', $number))
            ->forCompany($company)
            ->withCode('CODE-'.$number)
            ->withName($name);
        $chargeType = ($active ? $builder : $builder->inactive())->build();
        $this->em()->persist($chargeType);

        return $chargeType;
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    /** @return array<string, mixed> */
    private function getJson(KernelBrowser $client, string $url): array
    {
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function error(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error'];
    }
}
