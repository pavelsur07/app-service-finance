<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Controller;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\PaymentPlan\PaymentPlanType;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class CashflowCategoryListApiTest extends WebTestCaseBase
{
    private const URL = '/api/cash/cashflow-categories';

    public function testListDescribesRowsUsageAndDeleteRefusal(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $operating = $this->system($company, 'Операционная деятельность', 10, CashflowCategory::CODE_OPERATING);
        $group = $this->category($company, 'Выплаты', 10, $operating)->setOperationType(PaymentPlanType::OUTFLOW);
        $pl = PLCategoryBuilder::aPLCategory()->forCompany($company)->withName('Аренда офиса')->build();
        $this->em()->persist($pl);
        $rent = $this->category($company, 'Аренда', 10, $group)->setCode('RENT')->setAllowPlDocument(true)->setPlCategory($pl);
        $this->category($company, 'Старая', 20, $group)->setStatus(CashflowCategoryStatus::DISABLED);
        $tax = $this->category($company, 'Налоги', 30, $group);
        $tax->assignGroupCode('OP_OUT_TAX');
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $this->em()->persist($account);
        $this->em()->persist(CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($rent)->build());
        $deleted = CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid4()->toString())->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($tax)->build();
        $deleted->markDeleted(null);
        $this->em()->persist($deleted);
        $this->category($this->foreignCompany(), 'Чужая', 10);
        $this->em()->flush();

        $items = $this->items($client);

        self::assertSame(['Операционная деятельность', 'Выплаты', 'Аренда', 'Старая', 'Налоги'], array_column($items, 'name'));
        self::assertSame([true, 'both', 'OPERATING', true, null], [$items[0]['system'], $items[0]['flow'], $items[0]['flowKind'], $items[0]['canHaveChildren'], $items[0]['parentId']]);
        self::assertStringContainsString('Системную', $items[0]['blockedReason']);
        self::assertStringContainsString('дочерние статьи', $items[1]['blockedReason']);
        // Направление наследуется от группы.
        self::assertSame(['out', 'RENT', true, 'Аренда офиса', 1, 0], [$items[2]['flow'], $items[2]['code'], $items[2]['allowPlDocument'], $items[2]['plCategoryName'], $items[2]['transactions'], $items[2]['links']]);
        self::assertStringContainsString('По статье 1 операция ДДС.', $items[2]['blockedReason']);
        self::assertSame([true, null, null], [$items[3]['disabled'], $items[3]['plCategoryName'], $items[3]['blockedReason']]);
        self::assertStringContainsString('базового дерева', $items[4]['blockedReason']);
        self::assertSame([0, 1], [$items[4]['transactions'], $items[4]['deletedTransactions']]);
        self::assertSame([[false, true], [true, true], [true, false]], array_map(static fn (array $item): array => [$item['canMoveUp'], $item['canMoveDown']], \array_slice($items, 2)));
    }

    public function testQueryCountDoesNotGrowWithNumberOfCategories(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->linkedCategories($company, 0, 1);
        $this->countQueries($client);
        $one = $this->countQueries($client);

        $company = $this->em()->getRepository(Company::class)->find($company->getId());
        self::assertInstanceOf(Company::class, $company);
        $this->linkedCategories($company, 1, 10);

        self::assertSame($one, $this->countQueries($client));
    }

    public function testMoveSwapsWithNeighbourOfSameParent(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->category($company, 'Группа', 10);
        $a = $this->category($company, 'A', 1, $parent);
        $b = $this->category($company, 'B', 5, $parent);
        $c = $this->category($company, 'C', 7, $parent);
        $this->em()->flush();

        $this->move($client, $c, 'up');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Группа' => 10, 'A' => 1, 'C' => 5, 'B' => 7], $this->order($client));

        $this->move($client, $a, 'down');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Группа' => 10, 'C' => 1, 'A' => 5, 'B' => 7], $this->order($client));

        // Крайние позиции: порядок не меняется, причина названа.
        $this->move($client, $c, 'up');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('первая', $this->json($client)['error']['message']);
        $this->move($client, $b, 'down');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Группа' => 10, 'C' => 1, 'A' => 5, 'B' => 7], $this->order($client));
    }

    public function testMoveRenumbersEqualSort(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->category($company, 'S1', 0, id: '00000000-0000-4000-8000-000000000001');
        $this->category($company, 'S2', 0, id: '00000000-0000-4000-8000-000000000002');
        $last = $this->category($company, 'S3', 0, id: '00000000-0000-4000-8000-000000000003');
        $this->em()->flush();

        $this->move($client, $last, 'up');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['S1' => 10, 'S3' => 20, 'S2' => 30], $this->order($client));
    }

    public function testMoveKeepsSystemCategoriesInPlace(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->category($company, 'До', 0, id: '00000000-0000-4000-8000-000000000001');
        $before = $this->category($company, 'До 2', 0, id: '00000000-0000-4000-8000-000000000002');
        $system = $this->system($company, 'Операционная', 10, CashflowCategory::CODE_OPERATING);
        // Номер как у системной: место после неё держится только на id.
        $first = $this->category($company, 'Между 1', 10, id: 'f0000000-0000-4000-8000-000000000001');
        $second = $this->category($company, 'Между 2', 10, id: 'f0000000-0000-4000-8000-000000000002');
        $this->system($company, 'Финансовая', 20, CashflowCategory::CODE_FINANCING);
        $tail = $this->category($company, 'После', 25);
        $this->em()->flush();

        self::assertSame(
            ['До' => [false, true], 'До 2' => [true, false], 'Операционная' => [false, false], 'Между 1' => [false, true], 'Между 2' => [true, false], 'Финансовая' => [false, false], 'После' => [false, false]],
            array_map(static fn (array $item): array => [$item['canMoveUp'], $item['canMoveDown']], array_column($this->items($client), null, 'name')),
        );

        $this->move($client, $second, 'up');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['До' => 0, 'До 2' => 0, 'Операционная' => 10, 'Между 2' => 13, 'Между 1' => 16, 'Финансовая' => 20, 'После' => 25], $this->order($client));

        $this->move($client, $before, 'up');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['До 2' => -10, 'До' => 0, 'Операционная' => 10, 'Между 2' => 13, 'Между 1' => 16, 'Финансовая' => 20, 'После' => 25], $this->order($client));

        foreach ([[$system, 'down', 'Системную'], [$first, 'down', 'через системную'], [$tail, 'up', 'через системную']] as [$category, $direction, $message]) {
            $this->move($client, $category, $direction);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString($message, $this->json($client)['error']['message']);
        }
    }

    public function testMoveExplainsWhenNoRoomBetweenSystemCategories(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->system($company, 'Операционная', 10, CashflowCategory::CODE_OPERATING);
        $first = $this->category($company, 'A', 11, id: '00000000-0000-4000-8000-000000000001');
        $this->category($company, 'B', 11, id: '00000000-0000-4000-8000-000000000002');
        $this->system($company, 'Финансовая', 12, CashflowCategory::CODE_FINANCING);
        $this->em()->flush();

        $this->move($client, $first, 'down');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('не осталось места', $this->json($client)['error']['message']);
        self::assertSame(['Операционная' => 10, 'A' => 11, 'B' => 11, 'Финансовая' => 12], $this->order($client));
    }

    public function testMoveSwapsWithoutRenumberingWhenOnlyOtherCategoriesShareSort(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->system($company, 'Операционная', 10, CashflowCategory::CODE_OPERATING);
        $first = $this->category($company, 'A', 11);
        $this->category($company, 'B', 12);
        $this->category($company, 'C', 13, id: '00000000-0000-4000-8000-000000000001');
        $this->category($company, 'D', 13, id: '00000000-0000-4000-8000-000000000002');
        $this->system($company, 'Финансовая', 14, CashflowCategory::CODE_FINANCING);
        $this->em()->flush();

        $this->move($client, $first, 'down');

        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Операционная' => 10, 'B' => 11, 'A' => 12, 'C' => 13, 'D' => 13, 'Финансовая' => 14], $this->order($client));
    }

    public function testMutationsRequireCsrfCompanyScopeAndValidDirection(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $a = $this->category($company, 'A', 10);
        $this->category($company, 'B', 20);
        $foreignCompany = $this->foreignCompany();
        $this->category($foreignCompany, 'X', 10);
        $foreign = $this->category($foreignCompany, 'Y', 20);
        $this->em()->flush();

        $client->request('POST', self::URL.'/'.$a->getId().'/move', [], [], ['CONTENT_TYPE' => 'application/json'], '{"direction":"down"}');
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', self::URL.'/'.$a->getId());
        self::assertResponseStatusCodeSame(403);

        $this->move($client, $foreign, 'up');
        self::assertResponseStatusCodeSame(404);
        $client->request('DELETE', self::URL.'/'.$foreign->getId(), [], [], $this->headers($client));
        self::assertResponseStatusCodeSame(404);

        $this->move($client, $a, 'sideways');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['A' => 10, 'B' => 20], $this->order($client));
    }

    public function testDeleteRemovesFreeCategoryAndExplainsRefusal(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->category($company, 'Группа', 10);
        $used = $this->category($company, 'Аренда', 10, $parent);
        $free = $this->category($company, 'Реклама', 20, $parent);
        $account = MoneyAccountBuilder::aMoneyAccount()->forCompany($company)->build();
        $this->em()->persist($account);
        $this->em()->persist(CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($used)->build());
        $this->em()->flush();

        foreach ([[$parent, 'дочерние статьи'], [$used, 'По статье 1 операция ДДС.']] as [$category, $message]) {
            $client->request('DELETE', self::URL.'/'.$category->getId(), [], [], $this->headers($client));
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString($message, $this->json($client)['error']['message']);
        }

        $client->request('DELETE', self::URL.'/'.$free->getId(), [], [], $this->headers($client));
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Группа' => 10, 'Аренда' => 10], $this->order($client));
    }

    public function testReadOnlyMemberSeesListWithoutActions(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, 'A', 10);
        $this->category($company, 'B', 20);
        $this->em()->flush();
        self::assertTrue($this->pageProps($client)['canWrite']);

        $company = $this->em()->getRepository(Company::class)->find($company->getId());
        self::assertInstanceOf(Company::class, $company);
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Read Finance', [Module::FINANCE->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        self::assertFalse($this->pageProps($client)['canWrite']);
        self::assertCount(2, $this->items($client));
        $this->move($client, $category, 'down');
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', self::URL.'/'.$category->getId(), [], [], $this->headers($client));
        self::assertResponseStatusCodeSame(403);
    }

    public function testNewFormPreselectsOnlySuitableParent(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $chain = [];
        for ($level = 1; $level <= CashflowCategory::MAX_LEVEL; ++$level) {
            $chain[$level] = $this->category($company, 'L'.$level, 10, $chain[$level - 1] ?? null);
        }
        $technical = $this->system($company, 'Технические операции', 40, CashflowCategory::CODE_TECHNICAL, CashflowFlowKind::TECHNICAL);
        $foreign = $this->category($this->foreignCompany(), 'Чужая', 10);
        $this->em()->flush();

        foreach ([[$chain[4]->getId(), $chain[4]->getId()], [$chain[5]->getId(), ''], [$technical->getId(), ''], [$foreign->getId(), ''], ['garbage', '']] as [$requested, $expected]) {
            $crawler = $client->request('GET', '/cashflow-categories/new?parent='.$requested);
            self::assertResponseIsSuccessful();
            self::assertSame($expected, $crawler->filter('#cashflow-category-new-form')->form()->getValues()['cashflow_category[parent]'] ?? null);
        }
    }

    private function login(KernelBrowser $client): Company
    {
        $user = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }

    private function foreignCompany(): Company
    {
        $user = UserBuilder::aUser()->withIndex(random_int(100000, 199999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(100000, 199999))->withOwner($user)->build();
        $this->em()->persist($user);
        $this->em()->persist($company);

        return $company;
    }

    private function category(Company $company, string $name, int $sort, ?CashflowCategory $parent = null, ?string $id = null): CashflowCategory
    {
        $category = (new CashflowCategory($id ?? Uuid::uuid7()->toString(), $company))->setName($name)->setSort($sort)->setParent($parent);
        $this->em()->persist($category);

        return $category;
    }

    private function system(Company $company, string $name, int $sort, string $code, CashflowFlowKind $kind = CashflowFlowKind::OPERATING): CashflowCategory
    {
        return $this->category($company, $name, $sort, id: \sprintf('10000000-0000-4000-8000-%012d', $sort))->setFlowKind($kind)->markAsSystem($code);
    }

    /** Группы со вложенной статьёй, у каждой — своя статья ОПиУ. */
    private function linkedCategories(Company $company, int $from, int $count): void
    {
        for ($i = $from; $i < $from + $count; ++$i) {
            $pl = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid4()->toString())->forCompany($company)->withName('ОПиУ '.$i)->build();
            $this->em()->persist($pl);
            $this->category($company, 'Вложенная '.$i, 10, $this->category($company, 'Группа '.$i, $i))->setPlCategory($pl);
        }
        $this->em()->flush();
    }

    private function move(KernelBrowser $client, CashflowCategory $category, string $direction): void
    {
        $client->request('POST', self::URL.'/'.$category->getId().'/move', [], [], $this->headers($client) + ['CONTENT_TYPE' => 'application/json'], json_encode(['direction' => $direction], \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function headers(KernelBrowser $client): array
    {
        return ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
    }

    /** @return list<array<string, mixed>> */
    private function items(KernelBrowser $client): array
    {
        $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        return $this->json($client)['items'];
    }

    /** @return array<string, int> название → номер, в порядке списка */
    private function order(KernelBrowser $client): array
    {
        $sorts = $this->em()->getConnection()->fetchAllKeyValue('SELECT id::text, sort FROM cashflow_categories');

        return array_map(static fn (array $item): int => (int) $sorts[$item['id']], array_column($this->items($client), null, 'name'));
    }

    private function countQueries(KernelBrowser $client): int
    {
        $this->em()->clear();
        $client->enableProfiler();
        $this->items($client);
        $profile = $client->getProfile();
        self::assertNotFalse($profile);
        self::assertNotNull($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /** @return array<string, mixed> */
    private function pageProps(KernelBrowser $client): array
    {
        $crawler = $client->request('GET', '/cashflow-categories/');
        self::assertResponseIsSuccessful();

        return json_decode((string) $crawler->filter('[data-island="cashflow-categories"]')->attr('data-props'), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
