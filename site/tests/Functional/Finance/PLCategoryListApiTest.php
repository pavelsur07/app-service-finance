<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Cash\CashflowCategoryBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class PLCategoryListApiTest extends WebTestCaseBase
{
    private const URL = '/api/finance/pl-categories';

    public function testUsageIncludesIdleAndSharesWithoutCountingOtherCompany(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $unused = $this->category($company, 'Сезон', 10);
        $main = $this->category($company, 'Услуги', 20);
        $this->category($this->foreignCompany(), 'Чужая', 10);
        $this->document($company, $main, 2);
        $this->em()->flush();
        $client->jsonRequest('POST', '/pl-categories/assistant/usage', ['from' => date('Y').'-01', 'to' => date('Y').'-12'], $this->headers($client));
        self::assertResponseIsSuccessful();
        $result = $this->json($client);
        self::assertCount(2, $result['paths']);
        self::assertSame([$unused->getId()], $result['issues'][0]['ids']);
        self::assertSame('unused', $result['issues'][0]['kind']);
        self::assertSame('zero', $result['issues'][1]['kind']);
        self::assertStringContainsString('status=ACTIVE', $result['issues'][1]['url']);
        $client->jsonRequest('POST', '/pl-categories/assistant/advice', ['goal' => 'create', 'title' => 'Услуги', 'instruction' => ''], $this->headers($client));
        self::assertResponseIsSuccessful();
        self::assertSame('disabled', $this->json($client)['state']);
        self::assertContains($main->getId(), $this->json($client)['similar']);
    }

    public function testAuditIsScopedAndDoesNotSaveFormula(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $sum = $this->category($company, 'Итого', 10, code: 'TOTAL', type: PLCategoryType::SUBTOTAL);
        $fee = $this->category($company, 'Сбор', 10, $sum);
        $other = $this->category($this->foreignCompany(), 'Чужая', 20);
        $this->em()->flush();
        $url = '/pl-categories/assistant/';
        $client->jsonRequest('POST', $url.'audit', []);
        self::assertResponseStatusCodeSame(403);
        $client->jsonRequest('POST', $url.'audit', [], $this->headers($client));
        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->json($client)['paths']);
        $client->jsonRequest('POST', $url.'explain', ['id' => $fee->getId()], $this->headers($client));
        self::assertResponseIsSuccessful();
        self::assertEquals(1, $this->json($client)['effect'][$sum->getId()]);
        $client->jsonRequest('POST', $url.'explain', ['id' => $other->getId()], $this->headers($client));
        self::assertResponseStatusCodeSame(404);
        $client->jsonRequest('POST', $url.'formula', ['id' => $sum->getId(), 'code' => 'TOTAL', 'formula' => 'TOTAL+1'], $this->headers($client));
        self::assertResponseIsSuccessful();
        self::assertContains('cycle', array_column($this->json($client)['issues'], 'kind'));
        $client->request('GET', self::URL);
        self::assertNull($this->json($client)['items'][0]['formula']);
    }

    public function testListDescribesRowsUsageAndBrokenFormulas(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $revenue = $this->category($company, 'Выручка', 10, code: 'REV', type: PLCategoryType::SUBTOTAL, flow: PLFlow::INCOME);
        $returns = $this->category($company, 'Возвраты', 10, $revenue, 'RET', flow: PLFlow::INCOME)->setWeightInParent('-1.0000');
        $kpi = $this->category($company, 'Маржа', 20, code: 'MARGIN', type: PLCategoryType::KPI, flow: PLFlow::NONE)->setFormula('RET / OLD * TAX_RATE');
        $leaf = $this->category($company, 'Прочее', 30)->setFormula('GONE');
        $cashflow = CashflowCategoryBuilder::aCashflowCategory()->withCompany($company)->withName('Возврат покупателю')->build();
        $cashflow->setPlCategory($returns);
        $this->em()->persist($cashflow);
        $this->document($company, $returns, 2);
        $this->document($company, $returns, 1)->markDeleted(null, 'test');
        $foreign = $this->foreignCompany();
        $this->category($foreign, 'Чужая', 10);
        $this->em()->flush();

        $client->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        $items = $this->json($client)['items'];
        self::assertSame(['Выручка', 'Возвраты', 'Маржа', 'Прочее'], array_column($items, 'name'));

        self::assertSame(['SUBTOTAL', 'INCOME', 'REV', null], [$items[0]['type'], $items[0]['flow'], $items[0]['code'], $items[0]['parentId']]);
        self::assertStringContainsString('1 вложенная статья', $items[0]['blockedReason']);

        self::assertSame($revenue->getId(), $items[1]['parentId']);
        self::assertTrue($items[1]['subtracted']);
        // Операция удалённого документа в «Используется» не входит, но удалению мешает.
        self::assertSame([2, 1], [$items[1]['documentOperations'], $items[1]['links']]);
        self::assertStringContainsString('в удалённых документах', $items[1]['blockedReason']);
        self::assertContains(
            ['href' => '/cashflow-categories/'.$cashflow->getId().'/edit', 'label' => 'Статья ДДС «Возврат покупателю»'],
            $items[1]['exitLinks'],
        );
        self::assertSame(['Маржа'], $items[1]['usedInFormulas']);

        self::assertSame($kpi->getId(), $items[2]['id']);
        self::assertSame('RET / OLD * TAX_RATE', $items[2]['formula']);
        self::assertSame(['OLD'], $items[2]['unknownCodes']);
        self::assertNull($items[2]['blockedReason']);

        // Формулу статьи ввода отчёт не считает — предупреждать не о чем.
        self::assertSame($leaf->getId(), $items[3]['id']);
        self::assertNull($items[3]['formula']);
        self::assertSame([], $items[3]['unknownCodes']);
    }

    public function testFormulasAreReadAsReportReadsThem(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $this->category($company, 'Продажи', 10, code: 'REVENUE');
        $this->category($company, 'Сумма', 20, code: 'SUM');
        // Регистр отчёту не важен; имя функции — не код, но только перед скобкой.
        $this->category($company, 'Маржа', 30, type: PLCategoryType::KPI)->setFormula('Sum(revenue, old)');
        $this->category($company, 'Доля', 40, type: PLCategoryType::KPI)->setFormula('REVENUE - IF');
        $this->em()->flush();

        $client->request('GET', self::URL);
        $items = $this->json($client)['items'];

        self::assertSame('Sum(revenue, old)', $items[2]['formula']);
        self::assertSame(['OLD'], $items[2]['unknownCodes']);
        self::assertSame(['IF'], $items[3]['unknownCodes']);
        self::assertSame(['Маржа', 'Доля'], $items[0]['usedInFormulas']);
        self::assertSame([], $items[1]['usedInFormulas']);

        // То же предупреждение — в диалоге карточки.
        $crawler = $client->request('GET', '/pl-categories/'.$items[0]['id'].'/edit');
        self::assertStringContainsString(
            'Код REVENUE используется в формулах: «Маржа», «Доля».',
            (string) $crawler->filter('[data-confirm-title="Удалить статью?"]')->first()->attr('data-confirm-body'),
        );
    }

    public function testQueryCountDoesNotGrowWithNumberOfCategories(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $user = $company->getUser();
        self::assertNotNull($user);
        $this->category($company, 'Первая', 10);
        $this->em()->flush();
        $this->countQueries($client);
        $one = $this->countQueries($client);

        $company = $this->em()->getRepository(Company::class)->find($company->getId());
        self::assertInstanceOf(Company::class, $company);
        for ($i = 0; $i < 10; ++$i) {
            $parent = $this->category($company, 'Группа '.$i, 20 + $i, type: PLCategoryType::SUBTOTAL);
            $this->category($company, 'Вложенная '.$i, 10, $parent);
        }
        $this->em()->flush();

        self::assertSame($one, $this->countQueries($client));
    }

    public function testMoveSwapsWithNeighbourOfSameParent(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = $this->category($company, 'Группа', 10, type: PLCategoryType::SUBTOTAL);
        $a = $this->category($company, 'A', 1, $parent);
        $b = $this->category($company, 'B', 2, $parent);
        $c = $this->category($company, 'C', 3, $parent);
        $this->em()->flush();

        $this->move($client, $c, 'up');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Группа' => 10, 'A' => 1, 'C' => 2, 'B' => 3], $this->order($client));

        $this->move($client, $a, 'down');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Группа' => 10, 'C' => 1, 'A' => 2, 'B' => 3], $this->order($client));

        // Крайние позиции: порядок не меняется, причина названа.
        $this->move($client, $c, 'up');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('первая', $this->json($client)['error']['message']);
        $this->move($client, $b, 'down');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Группа' => 10, 'C' => 1, 'A' => 2, 'B' => 3], $this->order($client));
    }

    public function testMoveRenumbersEqualAndGappedSortOrder(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $ids = [];
        foreach ([1, 2, 3] as $i) {
            $ids[$i] = \sprintf('00000000-0000-4000-8000-00000000000%d', $i);
            $this->em()->persist(PLCategoryBuilder::aPLCategory()->withId($ids[$i])->forCompany($company)->withName('S'.$i)->build()->setSortOrder(0));
        }
        $this->em()->flush();

        $this->post($client, $ids[3], 'up');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['S1' => 10, 'S3' => 20, 'S2' => 30], $this->order($client));

        $this->em()->getConnection()->executeStatement('UPDATE pl_categories SET sort_order = 500 WHERE id = ?', [$ids[2]]);
        $this->post($client, $ids[1], 'down');
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['S3' => 10, 'S1' => 20, 'S2' => 30], $this->order($client));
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
        self::assertSame('Статья не найдена.', $this->json($client)['error']['message']);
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
        $parent = $this->category($company, 'Группа', 10, type: PLCategoryType::SUBTOTAL);
        $child = $this->category($company, 'Вложенная', 10, $parent);
        $this->em()->flush();

        $client->request('DELETE', self::URL.'/'.$parent->getId(), [], [], $this->headers($client));
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('1 вложенная статья', $this->json($client)['error']['message']);

        $client->request('DELETE', self::URL.'/'.$child->getId(), [], [], $this->headers($client));
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['Группа' => 10], $this->order($client));
    }

    public function testReadOnlyMemberSeesListWithoutActions(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, 'A', 10);
        $this->category($company, 'B', 20);
        $crawler = $client->request('GET', '/pl-categories/');
        self::assertResponseIsSuccessful();
        self::assertTrue($this->props($crawler->filter('[data-island="pl-categories"]')->attr('data-props'))['canWrite']);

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

        $crawler = $client->request('GET', '/pl-categories/');
        self::assertResponseIsSuccessful();
        self::assertFalse($this->props($crawler->filter('[data-island="pl-categories"]')->attr('data-props'))['canWrite']);
        $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $this->move($client, $category, 'down');
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', self::URL.'/'.$category->getId(), [], [], $this->headers($client));
        self::assertResponseStatusCodeSame(403);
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

    private function category(Company $company, string $name, int $sortOrder, ?PLCategory $parent = null, ?string $code = null, PLCategoryType $type = PLCategoryType::LEAF_INPUT, PLFlow $flow = PLFlow::EXPENSE): PLCategory
    {
        $category = PLCategoryBuilder::aPLCategory()->forCompany($company)->withName($name)->withParent($parent)->withCode($code)->withType($type)->withFlow($flow)->build();
        $category->setSortOrder($sortOrder);
        $this->em()->persist($category);

        return $category;
    }

    private function document(Company $company, PLCategory $category, int $operations): Document
    {
        $document = new Document(Uuid::uuid4()->toString(), $company);
        for ($i = 0; $i < $operations; ++$i) {
            $operation = new DocumentOperation();
            $operation->setCategory($category);
            $operation->setAmount('10.00');
            $document->addOperation($operation);
        }
        $this->em()->persist($document);

        return $document;
    }

    private function move(KernelBrowser $client, PLCategory $category, string $direction): void
    {
        $this->post($client, (string) $category->getId(), $direction);
    }

    private function post(KernelBrowser $client, string $id, string $direction): void
    {
        $client->request('POST', self::URL.'/'.$id.'/move', [], [], $this->headers($client) + ['CONTENT_TYPE' => 'application/json'], json_encode(['direction' => $direction], \JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function headers(KernelBrowser $client): array
    {
        return ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')];
    }

    /** @return array<string, int> название → порядок, как в списке */
    private function order(KernelBrowser $client): array
    {
        $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $sortOrders = $this->em()->getConnection()->fetchAllKeyValue('SELECT id::text, sort_order FROM pl_categories');
        $order = [];
        foreach ($this->json($client)['items'] as $item) {
            $order[$item['name']] = (int) $sortOrders[$item['id']];
        }

        return $order;
    }

    private function countQueries(KernelBrowser $client): int
    {
        $this->em()->clear();
        $client->enableProfiler();
        $client->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertNotFalse($profile);
        self::assertNotNull($profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);

        return $collector->getQueryCount();
    }

    /** @return array<string, mixed> */
    private function props(?string $json): array
    {
        return json_decode((string) $json, true, 512, \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
