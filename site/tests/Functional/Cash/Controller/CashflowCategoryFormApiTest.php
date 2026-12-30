<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Cash\CashImportApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Форма статьи ДДС через JSON API: варианты, карточка, создание и правка. */
final class CashflowCategoryFormApiTest extends WebTestCaseBase
{
    use CashImportApi;

    private const string URL = '/api/cash/cashflow-categories';

    public function testFormOffersAllowedParentsAndPreselectsSuitableOne(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $operating = $this->category($company, 'Операционная')->markAsSystem(CashflowCategory::CODE_OPERATING);
        $technical = $this->category($company, 'Технические')->setFlowKind(CashflowFlowKind::TECHNICAL)->markAsSystem(CashflowCategory::CODE_TECHNICAL);
        $chain = [];
        for ($level = 1; $level <= CashflowCategory::MAX_LEVEL; ++$level) {
            $chain[$level] = $this->category($company, 'L'.$level, $chain[$level - 1] ?? null);
        }
        $foreign = $this->category($this->foreignCompany(), 'Чужая');
        $pl = PLCategoryBuilder::aPLCategory()->forCompany($company)->withName('Аренда офиса')->build();
        $this->em()->persist($pl);
        $this->em()->flush();

        $form = $this->ok($client, 'GET', self::URL.'/form');
        self::assertEqualsCanonicalizing([$operating->getId(), ...array_map(static fn (CashflowCategory $item): ?string => $item->getId(), array_values($chain))], array_column($form['parents'], 'id'));
        self::assertSame([['id' => $pl->getId(), 'name' => 'Аренда офиса', 'level' => 1]], $form['plCategories']);

        foreach ([[$chain[4]->getId(), $chain[4]->getId()], [$chain[5]->getId(), null], [$technical->getId(), null], [$foreign->getId(), null], ['garbage', null]] as [$requested, $expected]) {
            self::assertSame($expected, $this->ok($client, 'GET', self::URL.'/form?parent='.$requested)['parentId']);
        }
    }

    public function testCreateIsRepeatableByIdAndRefusesOtherData(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->category($company, 'Инвестиции')->setFlowKind(CashflowFlowKind::INVESTING);
        $this->em()->flush();
        $body = $this->body(['id' => Uuid::uuid7()->toString(), 'name' => ' Оборудование ', 'code' => 'equip', 'parentId' => $parent->getId()]);

        self::assertSame(['id' => $body['id']], $this->ok($client, 'POST', self::URL, $body));
        self::assertSame(['id' => $body['id']], $this->ok($client, 'POST', self::URL, $body));
        self::assertSame(2, $this->categoryCount($company));

        $saved = $this->saved($body['id']);
        self::assertSame(['Оборудование', 'EQUIP', $parent->getId(), CashflowFlowKind::INVESTING], [$saved->getName(), $saved->getCode(), $saved->getParent()?->getId(), $saved->getFlowKind()]);

        $this->fails($client, 409, 'cashflow_category_already_saved', 'POST', self::URL, ['name' => 'Другая'] + $body);
        self::assertSame('Оборудование', $this->saved($body['id'])->getName());
    }

    public function testRepeatWithUnparsedFieldIsNotReportedAsSaved(): void
    {
        $client = static::createClient();
        $this->login($client);
        $this->em()->flush();
        $body = $this->body(['id' => Uuid::uuid7()->toString()]);
        $this->ok($client, 'POST', self::URL, $body);

        foreach ([['code' => 'аренда'], ['plCategoryId' => Uuid::uuid7()->toString()]] as $change) {
            $this->fails($client, 409, 'cashflow_category_already_saved', 'POST', self::URL, $change + $body);
        }
    }

    public function testRepeatThatWaitedForParallelOneReturnsSameCategory(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->em()->flush();
        $body = $this->body(['id' => Uuid::uuid7()->toString()]);
        $this->ok($client, 'POST', self::URL, $body);

        // Повтор искал статью до коммита первого запроса: первый поиск её не видит.
        foreach ([[$body, 201], [['name' => 'Другая'] + $body, 409]] as [$repeat, $status]) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $owner = $this->em()->find(Company::class, $company->getId())?->getUser();
            self::assertNotNull($owner);
            $client->loginUser($owner);
            $this->setClientSessionValue($client, 'active_company_id', $company->getId());
            $token = $this->csrfToken($client, 'cash_api');
            $client->disableReboot();
            static::getContainer()->set(CashflowCategoryRepository::class, new class(static::getContainer()->get('doctrine')) extends CashflowCategoryRepository {
                private bool $hidden = true;

                public function findOneByIdAndCompanyId(string $id, string $companyId): ?CashflowCategory
                {
                    if ($this->hidden) {
                        $this->hidden = false;

                        return null;
                    }

                    return parent::findOneByIdAndCompanyId($id, $companyId);
                }
            });
            $client->jsonRequest('POST', self::URL, $repeat, ['HTTP_X_CSRF_TOKEN' => $token]);
            self::assertResponseStatusCodeSame($status, (string) $client->getResponse()->getContent());
        }
        self::assertSame(1, $this->categoryCount($company));
    }

    public function testCreateRefusesForeignReferencesAndBadFields(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->category($company, 'Аренда')->setCode('RENT');
        $foreignCompany = $this->foreignCompany();
        $foreign = $this->category($foreignCompany, 'Чужая');
        $foreignPl = PLCategoryBuilder::aPLCategory()->forCompany($foreignCompany)->withName('Чужая')->build();
        $this->em()->persist($foreignPl);
        $this->em()->flush();

        foreach ([
            ['parent', ['parentId' => $foreign->getId()]],
            ['plCategory', ['plCategoryId' => $foreignPl->getId()]],
            ['name', ['name' => '   ']],
            ['name', ['name' => null]],
            ['name', ['name' => str_repeat('я', 256)]],
            ['sort', ['sort' => null]],
            ['sort', ['sort' => 2_147_483_648]],
            ['id', ['id' => '']],
            ['code', ['code' => 'код']],
            ['code', ['code' => CashflowCategory::CODE_OPERATING]],
            ['flowKind', ['flowKind' => 'TECHNICAL']],
        ] as [$field, $change]) {
            $error = $this->fails($client, 422, 'validation_failed', 'POST', self::URL, $this->body($change + ['id' => Uuid::uuid7()->toString()]));
            self::assertArrayHasKey($field, $error['fields'], (string) json_encode([$change, $error], \JSON_UNESCAPED_UNICODE));
        }
        $this->fails($client, 422, 'validation_failed', 'POST', self::URL, $this->body(['id' => Uuid::uuid7()->toString(), 'code' => 'rent']));
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL, $this->body(['id' => $foreign->getId()]));
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL, $this->body(['id' => null]));
        self::assertSame(1, $this->categoryCount($company));
    }

    public function testUpdateMovesToRootWithOwnFlowKindAndKeepsInheritedOne(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->category($company, 'Инвестиции')->setFlowKind(CashflowFlowKind::INVESTING);
        $category = $this->category($company, 'Аренда', $parent)->syncFlowKindWithParent();
        $child = $this->category($company, 'Вложенная', $category)->syncFlowKindWithParent();
        $this->em()->flush();
        $url = self::URL.'/'.$category->getId();

        $card = $this->ok($client, 'GET', $url);
        self::assertSame(['Аренда', $parent->getId(), 'INVESTING', false, false], [$card['name'], $card['parentId'], $card['flowKind'], $card['system'], $card['parentLocked']]);
        self::assertStringContainsString('дочерние статьи', $card['blockedReason']);
        self::assertSame([$parent->getId()], array_column($card['form']['parents'], 'id'), 'Себя и потомков родителем не выбрать');

        $this->ok($client, 'PUT', $url, $this->body(['name' => 'Аренда 2', 'parentId' => $parent->getId(), 'flowKind' => null]));
        self::assertSame(CashflowFlowKind::INVESTING, $this->saved((string) $category->getId())->getFlowKind());

        foreach (['name', 'sort'] as $field) {
            self::assertArrayHasKey($field, $this->fails($client, 422, 'validation_failed', 'PUT', $url, $this->body([$field => null]))['fields']);
        }
        $this->fails($client, 422, 'domain_rule_violated', 'PUT', $url, $this->body(['id' => Uuid::uuid7()->toString()]));
        $error = $this->fails($client, 422, 'validation_failed', 'PUT', $url, $this->body(['parentId' => $child->getId()]));
        self::assertArrayHasKey('parent', $error['fields']);

        $this->ok($client, 'PUT', $url, $this->body(['name' => 'Аренда 2', 'flowKind' => 'OPERATING']));
        $saved = $this->saved((string) $category->getId());
        self::assertNull($saved->getParent());
        self::assertSame([CashflowFlowKind::OPERATING, CashflowFlowKind::OPERATING], [$saved->getFlowKind(), $this->saved((string) $child->getId())->getFlowKind()]);
    }

    public function testSystemAndBaseTreeCategoriesKeepProtectedFields(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $system = $this->category($company, 'Операционная')->markAsSystem(CashflowCategory::CODE_OPERATING);
        $coded = $this->category($company, 'Налоги', $system)->assignGroupCode('OP_OUT_TAX');
        $this->em()->flush();
        $locked = ['name' => null, 'code' => null, 'sort' => null, 'flowKind' => null];

        $card = $this->ok($client, 'GET', self::URL.'/'.$system->getId());
        self::assertSame([true, true], [$card['system'], $card['parentLocked']]);
        $this->ok($client, 'PUT', self::URL.'/'.$system->getId(), $this->body($locked + ['description' => 'Основная']));
        self::assertSame('Основная', $this->saved((string) $system->getId())->getDescription());
        $this->fails($client, 422, 'validation_failed', 'PUT', self::URL.'/'.$system->getId(), $this->body(['name' => 'Иначе'] + $locked));

        self::assertSame([false, true], [$this->ok($client, 'GET', self::URL.'/'.$coded->getId())['system'], $this->ok($client, 'GET', self::URL.'/'.$coded->getId())['parentLocked']]);
        $this->ok($client, 'PUT', self::URL.'/'.$coded->getId(), $this->body(['name' => 'Налоги и сборы', 'flowKind' => null]));
        $this->fails($client, 422, 'validation_failed', 'PUT', self::URL.'/'.$coded->getId(), $this->body(['parentId' => $system->getId(), 'flowKind' => null]));
        $saved = $this->saved((string) $coded->getId());
        self::assertSame(['Налоги и сборы', $system->getId()], [$saved->getName(), $saved->getParent()?->getId()]);
        self::assertSame('Операционная', $this->saved((string) $system->getId())->getName());
    }

    public function testRequiresCsrfCompanyScopeAndWriteAccess(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, 'Аренда');
        $foreign = $this->category($this->foreignCompany(), 'Чужая');
        $this->em()->flush();
        $url = self::URL.'/'.$category->getId();
        $create = $this->body(['id' => Uuid::uuid7()->toString()]);

        $client->jsonRequest('POST', self::URL, $create);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('PUT', $url, $this->body());
        self::assertResponseStatusCodeSame(403);
        $this->fails($client, 404, 'not_found', 'GET', self::URL.'/'.$foreign->getId());
        $this->fails($client, 404, 'not_found', 'PUT', self::URL.'/'.$foreign->getId(), $this->body());

        $company = $this->em()->find(Company::class, $company->getId());
        self::assertInstanceOf(Company::class, $company);
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Read Finance', [Module::FINANCE->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        self::assertSame('Аренда', $this->ok($client, 'GET', $url)['name']);
        $this->fails($client, 403, 'access_denied', 'POST', self::URL, $create);
        $this->fails($client, 403, 'access_denied', 'PUT', $url, $this->body(['name' => 'Нельзя']));
        self::assertSame('Аренда', $this->saved((string) $category->getId())->getName());
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function body(array $change = []): array
    {
        return $change + ['id' => null, 'name' => 'Новая', 'code' => null, 'description' => null, 'status' => 'active', 'flowKind' => 'OPERATING', 'sort' => 10, 'parentId' => null, 'allowPlDocument' => false, 'plCategoryId' => null];
    }

    private function saved(string $id): CashflowCategory
    {
        $this->em()->clear();
        $category = $this->em()->getRepository(CashflowCategory::class)->find($id);
        self::assertInstanceOf(CashflowCategory::class, $category);

        return $category;
    }

    private function categoryCount(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM cashflow_categories WHERE company_id = ?', [$company->getId()]);
    }

    private function category(Company $company, string $name, ?CashflowCategory $parent = null): CashflowCategory
    {
        $category = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName($name)->setSort(10)->setParent($parent);
        $this->em()->persist($category);

        return $category;
    }

    private function login(KernelBrowser $client): Company
    {
        $company = $this->foreignCompany();
        $owner = $company->getUser();
        self::assertNotNull($owner);
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }

    private function foreignCompany(): Company
    {
        $user = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }
}
