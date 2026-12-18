<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Analytics\Infrastructure\Cache\SnapshotCacheInvalidator;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\ProjectDirection;
use App\Company\Security\AccessLevel;
use App\Company\Security\Module;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class DocumentJournalApiTest extends WebTestCaseBase
{
    public function testListsAreScopedAndTotalsCoverWholeSelection(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $otherUser = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $this->em()->persist($otherUser);
        $other = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($otherUser)->build();
        $this->em()->persist($other);
        $income = $this->category($company, PLFlow::INCOME);
        for ($i = 0; $i < 21; ++$i) {
            $this->document($company, 'MATCH-'.$i, $income);
        }
        $this->document($other, 'MATCH-foreign', $this->category($other, PLFlow::INCOME));
        $this->em()->flush();

        $client->request('GET', '/api/finance/documents?q=MATCH&page=2&projectDirection=garbage');
        self::assertResponseIsSuccessful();
        $data = $this->json($client);
        self::assertSame(21, $data['total']);
        self::assertSame(2, $data['page']);
        self::assertCount(1, $data['items']);
        self::assertSame('2100.00', $data['totals']['income']);
        self::assertSame('100.00', $data['items'][0]['income']);
        self::assertCount(2, $data['items'][0]['operations']);
        $uncategorized = array_values(array_filter($data['items'][0]['operations'], static fn (array $op): bool => null === $op['category']));
        self::assertSame('7.00', $uncategorized[0]['amount']);
        self::assertNull($uncategorized[0]['contribution']);
        self::assertNull($data['filters']['projectDirection']);

        $client->request('GET', '/api/finance/documents/operations?q=MATCH&direction=income');
        self::assertResponseIsSuccessful();
        $data = $this->json($client);
        self::assertSame(21, $data['total']);
        self::assertSame('2100.00', $data['totals']['income']);
        self::assertSame(2, $data['items'][0]['operationCount']);
        $client->request('GET', '/documents/resume');
        self::assertResponseRedirects('/documents/operations?q=MATCH&direction=income');
    }

    public function testOutOfRangePageIsNormalizedAndDeletedCategoryPreserved(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, PLFlow::INCOME);
        $doc = $this->document($company, 'DELETED', $category);
        $doc->markDeleted(null, 'test');
        $this->em()->flush();
        $client->request('GET', '/api/finance/documents/deleted', ['category' => $category->getId(), 'page' => '8', 'q' => 'no-match', 'dateFrom' => '2024-01-01']);
        self::assertResponseIsSuccessful();
        $data = $this->json($client);
        self::assertSame(1, $data['page']);
        self::assertSame(1, $data['total']);
        self::assertSame($category->getId(), $data['categoryId']);
        self::assertSame($category->getId(), $data['filters']['category']);
        self::assertNull($data['filters']['q']);
        self::assertNull($data['filters']['dateFrom']);
        self::assertSame($doc->getId(), $data['items'][0]['id']);
        self::assertNotNull($data['items'][0]['deletedAt']);
        $client->request('GET', '/api/finance/documents?page=3');
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json($client)['page']);
    }

    public function testDeleteAndRestoreRequireCsrfAndCompanyScope(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $document = $this->document($company, 'DELETE', $this->category($company, PLFlow::INCOME));
        $otherUser = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->asCompanyOwner()->build();
        $this->em()->persist($otherUser);
        $other = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($otherUser)->build();
        $this->em()->persist($other);
        $foreign = $this->document($other, 'FOREIGN', $this->category($other, PLFlow::INCOME));
        $this->em()->flush();
        $url = '/api/finance/documents/'.$document->getId();
        $foreignUrl = '/api/finance/documents/'.$foreign->getId();
        $token = $this->csrfToken($client, 'finance_documents_api');
        $headers = ['HTTP_X_CSRF_TOKEN' => $token];

        $client->request('DELETE', $url);
        self::assertResponseStatusCodeSame(403);
        $client->request('DELETE', $foreignUrl, [], [], $headers);
        self::assertResponseStatusCodeSame(404);
        $client->request('DELETE', $url, [], [], $headers);
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', '/api/finance/documents/deleted');
        self::assertSame($document->getId(), $this->json($client)['items'][0]['id']);
        $client->request('POST', $url.'/restore');
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', $foreignUrl.'/restore', [], [], $headers);
        self::assertResponseStatusCodeSame(404);
        $client->request('POST', $url.'/restore', [], [], $headers);
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', '/api/finance/documents/deleted');
        self::assertSame(0, $this->json($client)['total']);
        $client->request('GET', '/api/finance/documents');
        self::assertSame($document->getId(), $this->json($client)['items'][0]['id']);
    }

    public function testMutationRetryInvalidatesDashboardCacheAgain(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $document = $this->document($company, 'RETRY', $this->category($company, PLFlow::INCOME));
        $this->em()->flush();
        $url = '/api/finance/documents/'.$document->getId();
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')];

        foreach (['DELETE' => $url, 'POST' => $url.'/restore'] as $method => $path) {
            $client->request($method, $path, [], [], $headers);
            self::assertResponseStatusCodeSame(204);
            $version = static::getContainer()->get(SnapshotCacheInvalidator::class)->resolveVersionForCompany($company);

            // Если первый запрос успел записать документ, но не завершил сброс кэша,
            // повтор успешной мутации должен снова инвалидировать дашборд.
            $client->request($method, $path, [], [], $headers);
            self::assertResponseStatusCodeSame(204);
            self::assertGreaterThan($version, static::getContainer()->get(SnapshotCacheInvalidator::class)->resolveVersionForCompany($company));
        }
    }

    public function testReadOnlyFinanceMemberCannotDeleteOrRestore(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $category = $this->category($company, PLFlow::INCOME);
        $active = $this->document($company, 'ACTIVE', $category);
        $deleted = $this->document($company, 'DELETED', $category);
        $deleted->markDeleted(null, 'test');
        $member = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid4()->toString(), 'Read Finance', [Module::FINANCE->value => AccessLevel::READ->value], $company);
        $this->em()->persist($member);
        $this->em()->persist($role);
        $this->em()->persist(CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($member)->withAccessRole($role)->build());
        $this->em()->flush();
        $client->loginUser($member);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')];

        foreach (['/api/finance/documents', '/api/finance/documents/operations', '/api/finance/documents/deleted'] as $path) {
            $client->request('GET', $path);
            self::assertResponseIsSuccessful();
        }
        $client->request('DELETE', '/api/finance/documents/'.$active->getId(), [], [], $headers);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/api/finance/documents/'.$deleted->getId().'/restore', [], [], $headers);
        self::assertResponseStatusCodeSame(403);
    }

    public function testProjectChoicesPreserveHierarchyAndParentLinkLabel(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $parent = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Group');
        $child = new ProjectDirection(Uuid::uuid4()->toString(), $company, 'Leaf');
        $child->setParent($parent);
        $this->em()->persist($parent);
        $this->em()->persist($child);
        $this->em()->flush();

        $client->request('GET', '/api/finance/documents', ['projectDirection' => $parent->getId()]);
        self::assertResponseIsSuccessful();
        $data = $this->json($client);
        self::assertSame($parent->getId(), $data['filters']['projectDirection']);
        $projects = array_values(array_filter($data['choices']['projects'], static fn (array $project): bool => \in_array($project['id'], [$parent->getId(), $child->getId()], true)));
        self::assertSame([
            ['id' => $parent->getId(), 'label' => 'Group', 'hint' => null, 'level' => 1, 'selectable' => false],
            ['id' => $child->getId(), 'label' => 'Leaf', 'hint' => null, 'level' => 2, 'selectable' => true],
        ], $projects);
    }

    public function testOnlySelectedArchivedResponsibilityCenterIsAvailable(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $selected = new FinancialResponsibilityCenter((string) $company->getId(), 'SELECTED', 'Selected');
        $selected->archive();
        $otherArchived = new FinancialResponsibilityCenter((string) $company->getId(), 'ARCHIVED', 'Archived');
        $otherArchived->archive();
        $owner = $company->getUser();
        self::assertNotNull($owner);
        $otherCompany = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($owner)->build();
        $this->em()->persist($otherCompany);
        $foreign = new FinancialResponsibilityCenter((string) $otherCompany->getId(), 'FOREIGN', 'Foreign');
        $foreign->archive();
        foreach ([$selected, $otherArchived, $foreign] as $center) {
            $this->em()->persist($center);
        }
        $this->em()->flush();

        $client->request('GET', '/api/finance/documents', ['responsibilityCenter' => $selected->getId()]);
        self::assertResponseIsSuccessful();
        $centers = array_column($this->json($client)['choices']['responsibilityCenters'], 'label', 'id');
        self::assertSame('Selected', $centers[$selected->getId()]);
        self::assertArrayNotHasKey($otherArchived->getId(), $centers);
        $client->request('GET', '/api/finance/documents', ['responsibilityCenter' => $foreign->getId()]);
        self::assertResponseIsSuccessful();
        self::assertNotContains('Foreign', array_column($this->json($client)['choices']['responsibilityCenters'], 'label'));
    }

    public function testOlderRequestsCannotOverwriteTheLastJournalAddress(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $user = $company->getUser();
        self::assertNotNull($user);
        $userIdentifier = $user->getUserIdentifier();
        $companyId = (string) $company->getId();
        $legacyKey = 'finance.document_list.'.$userIdentifier.'.'.$companyId;
        $this->setClientSessionValue($client, $legacyKey, ['route' => 'document_index', 'query' => ['type' => 'OTHER']]);
        $session = static::getContainer()->get('session.factory')->createSession();
        $sessionId = $client->getCookieJar()->get($session->getName())?->getValue();
        self::assertNotNull($sessionId);
        $redisKey = 'finance.document_list:'.hash('sha256', implode("\0", [$sessionId, $userIdentifier, $companyId]));
        try {
            $client->request('GET', '/documents/resume');
            self::assertResponseRedirects('/documents/?type=OTHER');

            $now = microtime(true);
            $client->request('GET', '/api/finance/documents/operations', ['direction' => 'income'], [], ['REQUEST_TIME_FLOAT' => $now - 2]);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/api/finance/documents', ['type' => 'PAYROLL'], [], ['REQUEST_TIME_FLOAT' => $now - 3]);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/documents/resume');
            self::assertResponseRedirects('/documents/operations?direction=income');

            $client->request('GET', '/documents/', ['type' => 'TAXES'], [], ['REQUEST_TIME_FLOAT' => $now]);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/api/finance/documents/operations', ['direction' => 'expense'], [], ['REQUEST_TIME_FLOAT' => $now - 1]);
            self::assertResponseIsSuccessful();
            $client->request('GET', '/documents/resume');
            self::assertResponseRedirects('/documents/?type=TAXES');
        } finally {
            static::getContainer()->get('session.redis')->del([$redisKey]);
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

    private function category(Company $company, PLFlow $flow): PLCategory
    {
        $category = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid4()->toString())->forCompany($company)->withFlow($flow)->withName(Uuid::uuid4()->toString())->build();
        $this->em()->persist($category);

        return $category;
    }

    private function document(Company $company, string $number, PLCategory $category): Document
    {
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $document->setNumber($number);
        foreach ([[$category, '100.00'], [null, '7.00']] as [$article, $amount]) {
            $operation = new DocumentOperation();
            $operation->setCategory($article);
            $operation->setAmount($amount);
            $document->addOperation($operation);
            $this->em()->persist($operation);
        }
        $this->em()->persist($document);

        return $document;
    }

    /** @return array<string, mixed> */
    private function json(KernelBrowser $client): array
    {
        return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
