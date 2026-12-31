<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Security\AccessLevel;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLExpenseType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PLValueFormat;
use App\Finance\Repository\PLCategoryRepository;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Finance\FinanceApi;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

/** Форма статьи ОПиУ через JSON API: варианты, карточка, создание и правка. */
final class PLCategoryFormApiTest extends WebTestCaseBase
{
    use FinanceApi;

    private const string URL = '/api/finance/pl-categories';

    public function testFormOffersFittingParentsAndCodesForFormula(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $chain = [];
        for ($level = 1; $level <= PLCategory::MAX_LEVEL; ++$level) {
            $chain[$level] = $this->category($company, 'L'.$level, $chain[$level - 1] ?? null);
        }
        $chain[1]->setCode('REV')->setFlow(PLFlow::INCOME);
        $foreign = $this->category($this->newCompany(), 'Чужая')->setCode('ALIEN');
        $this->em()->flush();

        $form = $this->ok($client, 'GET', self::URL.'/form');
        self::assertSame(['L1', 'L2', 'L3', 'L4'], array_column($form['parents'], 'name'));
        self::assertSame([1, 2, 3, 4], array_column($form['parents'], 'level'));
        self::assertSame([['name' => 'L1', 'code' => 'REV', 'type' => 'LEAF_INPUT', 'flow' => 'INCOME']], $form['variables']);

        foreach ([[$chain[4]->getId(), $chain[4]->getId()], [$chain[5]->getId(), null], [$foreign->getId(), null], ['garbage', null]] as [$requested, $expected]) {
            self::assertSame($expected, $this->ok($client, 'GET', self::URL.'/form?parent='.$requested)['parentId']);
        }
    }

    public function testCreateIsRepeatableByIdAndRefusesOtherData(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->category($company, 'Расходы');
        $this->category($company, 'Первая', $parent)->setSortOrder(30);
        $this->em()->flush();
        $body = $this->body([
            'id' => Uuid::uuid7()->toString(), 'name' => ' Аренда ', 'code' => 'rent', 'parent' => $parent->getId(), 'type' => 'KPI', 'flow' => 'EXPENSE',
            'expenseType' => 'opex', 'format' => 'PERCENT', 'weightInParent' => '-0.5', 'formula' => 'REV * 2', 'calcOrder' => 7, 'sortOrder' => null,
        ]);

        self::assertSame(['id' => $body['id']], $this->ok($client, 'POST', self::URL, $body));
        self::assertSame(['id' => $body['id']], $this->ok($client, 'POST', self::URL, $body));
        self::assertSame(3, $this->categoryCount($company));

        $saved = $this->saved($body['id']);
        self::assertSame(
            ['Аренда', 'RENT', $parent->getId(), 2, 40, PLCategoryType::KPI, PLFlow::EXPENSE, PLExpenseType::OPEX, PLValueFormat::PERCENT, '-0.5000', 'REV * 2', 7, true],
            [$saved->getName(), $saved->getCode(), $saved->getParent()?->getId(), $saved->getLevel(), $saved->getSortOrder(), $saved->getType(), $saved->getFlow(), $saved->getExpenseType(), $saved->getFormat(), $saved->getWeightInParent(), $saved->getFormula(), $saved->getCalcOrder(), $saved->isVisible()],
        );

        foreach ([['name' => 'Другая'], ['flow' => 'INCOME'], ['weightInParent' => '1'], ['code' => 'код']] as $change) {
            $this->fails($client, 409, 'pl_category_already_saved', 'POST', self::URL, $change + $body);
        }
        self::assertSame('Аренда', $this->saved($body['id'])->getName());
    }

    public function testRepeatThatLostTheRaceReturnsSameCategory(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $body = $this->body(['id' => Uuid::uuid7()->toString()]);
        $this->ok($client, 'POST', self::URL, $body);

        // Повтор искал статью до commit первого запроса: дерево и первый поиск её не видят, запись упирается в ключ.
        foreach ([[$body, 201], [['name' => 'Другая'] + $body, 409]] as [$repeat, $status]) {
            self::ensureKernelShutdown();
            $client = static::createClient();
            $owner = $this->em()->find(Company::class, $company->getId())?->getUser();
            self::assertNotNull($owner);
            $client->loginUser($owner);
            $this->setClientSessionValue($client, 'active_company_id', $company->getId());
            $token = $this->csrfToken($client, 'finance_documents_api');
            $client->disableReboot();
            static::getContainer()->set(PLCategoryRepository::class, new class(static::getContainer()->get('doctrine')) extends PLCategoryRepository {
                private bool $hidden = true;

                public function findTreeByCompany(Company $company): array
                {
                    return [];
                }

                public function findOneForCompany(string $id, string $companyId): ?PLCategory
                {
                    if ($this->hidden) {
                        $this->hidden = false;

                        return null;
                    }

                    return parent::findOneForCompany($id, $companyId);
                }
            });
            $client->jsonRequest('POST', self::URL, $repeat, ['HTTP_X_CSRF_TOKEN' => $token]);
            self::assertResponseStatusCodeSame($status, (string) $client->getResponse()->getContent());
        }
        self::assertSame(1, $this->categoryCount($company));
    }

    public function testCreateRefusesForeignParentAndBadFields(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->category($company, 'Аренда')->setCode('RENT');
        $foreign = $this->category($this->newCompany(), 'Чужая');
        $this->em()->flush();

        foreach ([
            ['parent', ['parent' => $foreign->getId()]],
            ['name', ['name' => '   ']],
            ['name', ['name' => str_repeat('я', 256)]],
            ['id', ['id' => '']],
            ['code', ['code' => 'NET-PROFIT']],
            ['code', ['code' => 'vat_rate']],
            ['code', ['code' => str_repeat('A', 65)]],
            ['type', ['type' => 'OTHER']],
            ['flow', ['flow' => '0']],
            ['expenseType', ['expenseType' => 'VARIABLE']],
            ['format', ['format' => 'RUB']],
            ['weightInParent', ['weightInParent' => '']],
            ['weightInParent', ['weightInParent' => '1e3']],
            ['weightInParent', ['weightInParent' => '1000000']],
            ['calcOrder', ['calcOrder' => 2_147_483_648]],
        ] as [$field, $change]) {
            $error = $this->fails($client, 422, 'validation_failed', 'POST', self::URL, $this->body($change + ['id' => Uuid::uuid7()->toString()]));
            self::assertArrayHasKey($field, $error['fields'] ?? [], (string) json_encode([$change, $error], \JSON_UNESCAPED_UNICODE));
        }
        $error = $this->fails($client, 422, 'validation_failed', 'POST', self::URL, $this->body(['id' => Uuid::uuid7()->toString(), 'code' => 'rent']));
        self::assertStringContainsString('Код должен быть уникален', $error['message'].implode('', $error['fields'] ?? []));
        $this->fails($client, 422, 'domain_rule_violated', 'POST', self::URL, $this->body(['id' => null]));
        self::assertSame(1, $this->categoryCount($company));
    }

    public function testCardAndUpdateKeepSubtreeWithinDepth(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $root = $this->category($company, 'Расходы')->setCode('COSTS')->setType(PLCategoryType::SUBTOTAL);
        $group = $this->category($company, 'Группа', $root)->setCode('GROUP')->setIsVisible(false);
        $child = $this->category($company, 'Вложенная', $group);
        $this->category($company, 'Итог')->setType(PLCategoryType::KPI)->setFormula('group * 2');
        $deep = $this->category($company, 'D1');
        for ($level = 2; $level <= 4; ++$level) {
            $deep = $this->category($company, 'D'.$level, $deep);
        }
        $this->em()->flush();
        $url = self::URL.'/'.$group->getId();

        $card = $this->ok($client, 'GET', $url);
        self::assertSame(['Группа', 'GROUP', $root->getId(), '1.0000', ['Итог']], [$card['name'], $card['code'], $card['parentId'], $card['weightInParent'], $card['usedInFormulas']]);
        self::assertStringContainsString('вложенные статьи', mb_strtolower((string) $card['blockedReason']));
        self::assertNotSame([], $card['exitLinks']);
        // Себя, потомков и родителей, под которыми ветка выйдет за пять уровней, не предлагаем.
        self::assertSame(['Расходы', 'Итог', 'D1', 'D2', 'D3'], $this->sorted(array_column($card['form']['parents'], 'name'), ['Расходы', 'Итог', 'D1', 'D2', 'D3']));

        foreach ([$child->getId(), $group->getId(), $deep->getId()] as $parent) {
            $error = $this->fails($client, 422, 'validation_failed', 'PUT', $url, $this->body(['parent' => $parent]));
            self::assertArrayHasKey('parent', $error['fields']);
        }
        self::assertArrayHasKey('sortOrder', $this->fails($client, 422, 'validation_failed', 'PUT', $url, $this->body(['sortOrder' => null]))['fields']);
        $this->fails($client, 422, 'domain_rule_violated', 'PUT', $url, $this->body(['id' => Uuid::uuid7()->toString()]));
        self::assertSame('Группа', $this->saved((string) $group->getId())->getName());

        self::assertSame(['id' => $group->getId()], $this->ok($client, 'PUT', $url, $this->body(['name' => 'Группа 2', 'sortOrder' => 55])));
        $saved = $this->saved((string) $group->getId());
        self::assertSame(['Группа 2', null, 1, 55, false], [$saved->getName(), $saved->getParent(), $saved->getLevel(), $saved->getSortOrder(), $saved->isVisible()]);
        self::assertSame(2, $this->saved((string) $child->getId())->getLevel());
    }

    public function testRequiresCsrfCompanyScopeAndWriteAccess(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, 'Аренда');
        $foreign = $this->category($this->newCompany(), 'Чужая');
        $this->em()->flush();
        $url = self::URL.'/'.$category->getId();
        $create = $this->body(['id' => Uuid::uuid7()->toString()]);

        $client->jsonRequest('POST', self::URL, $create);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('PUT', $url, $this->body());
        self::assertResponseStatusCodeSame(403);
        $this->fails($client, 404, 'not_found', 'GET', self::URL.'/'.$foreign->getId());
        self::assertSame('Статья не найдена.', $this->fails($client, 404, 'not_found', 'PUT', self::URL.'/'.$foreign->getId(), $this->body())['message']);

        $this->loginMember($client, $company, AccessLevel::READ);
        self::assertSame('Аренда', $this->ok($client, 'GET', $url)['name']);
        $this->fails($client, 403, 'access_denied', 'POST', self::URL, $create);
        $this->fails($client, 403, 'access_denied', 'PUT', $url, $this->body(['name' => 'Нельзя']));
        self::assertSame('Аренда', $this->saved((string) $category->getId())->getName());
    }

    /**
     * @param list<string> $actual
     * @param list<string> $order
     *
     * @return list<string>
     */
    private function sorted(array $actual, array $order): array
    {
        usort($actual, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $actual;
    }

    /**
     * @param array<string, mixed> $change
     *
     * @return array<string, mixed>
     */
    private function body(array $change = []): array
    {
        return $change + [
            'id' => null, 'name' => 'Новая', 'code' => null, 'parent' => null, 'sortOrder' => 10, 'type' => 'LEAF_INPUT', 'flow' => 'NONE',
            'expenseType' => 'other', 'format' => 'MONEY', 'weightInParent' => '1.0000', 'formula' => null, 'calcOrder' => null,
        ];
    }

    private function saved(string $id): PLCategory
    {
        $this->em()->clear();
        $category = $this->em()->getRepository(PLCategory::class)->find($id);
        self::assertInstanceOf(PLCategory::class, $category);

        return $category;
    }

    private function categoryCount(Company $company): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT count(*) FROM pl_categories WHERE company_id = ?', [$company->getId()]);
    }

    private function category(Company $company, string $name, ?PLCategory $parent = null): PLCategory
    {
        $category = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($company)->withName($name)->withParent($parent)->build()->setSortOrder(10);
        $this->em()->persist($category);

        return $category;
    }
}
