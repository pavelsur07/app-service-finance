<?php

declare(strict_types=1);

namespace App\Tests\Functional\Finance;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyMember;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Регрессия: после захода в документ журнал «Документы ОПиУ» открывался сброшенным —
 * меню, хлебные крошки, «Отмена» и переход после сохранения вели на голый /documents/.
 */
final class DocumentListResumeTest extends WebTestCaseBase
{
    public function testResumeReturnsToLastFiltersAndPage(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        for ($i = 0; $i < 21; ++$i) {
            $this->persistDocument($company);
        }
        $this->login($client, $user, $company);

        $client->request('GET', '/documents/', ['type' => 'PAYROLL', 'status' => 'ACTIVE']);
        $client->request('GET', '/documents/', ['type' => 'OTHER', 'page' => '2', 'limit' => '20', 'foo' => 'bar']);
        self::assertResponseIsSuccessful();

        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/?page=2&limit=20&type=OTHER');
    }

    public function testResumeReturnsToOperationsTabWhenItWasLast(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $this->login($client, $user, $company);

        $client->request('GET', '/documents/', ['type' => 'PAYROLL']);
        $client->request('GET', '/documents/operations', ['direction' => 'income']);
        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/operations?direction=income');
    }

    public function testCounterpartyFilterIsRemembered(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $this->login($client, $user, $company);
        $counterpartyId = Uuid::uuid4()->toString();

        $client->request('GET', '/documents/operations', ['counterpartyId' => $counterpartyId]);
        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/operations?counterpartyId='.$counterpartyId);
    }

    public function testResetAllIsRememberedAsEmptyJournal(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $this->login($client, $user, $company);

        $client->request('GET', '/documents/', ['type' => 'PAYROLL']);
        // «Сбросить всё» ведёт на сам список без параметров.
        $client->request('GET', '/documents/');
        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/');
    }

    public function testResumeWithoutSavedStateOpensJournal(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $this->login($client, $user, $company);

        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/');
    }

    public function testFiltersOfAnotherCompanyAreNotApplied(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $other = CompanyBuilder::aCompany()->withIndex(random_int(10000, 99999))->withOwner($user)->build();
        $this->em()->persist($other);
        $this->em()->flush();
        $this->login($client, $user, $company);

        $client->request('GET', '/documents/', ['type' => 'PAYROLL']);
        $this->setClientSessionValue($client, 'active_company_id', $other->getId());
        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/');
    }

    public function testColleagueInSameBrowserDoesNotGetPreviousUsersFilters(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->prepareCompanyContext();
        $colleague = UserBuilder::aUser()->withIndex(random_int(10000, 99999))->build();
        $member = CompanyMemberBuilder::aMember()->withId(Uuid::uuid4()->toString())->withCompany($company)->withUser($colleague)->withRole(CompanyMember::ROLE_OWNER)->build();
        $this->em()->persist($colleague);
        $this->em()->persist($member);
        $this->em()->flush();

        $this->login($client, $owner, $company);
        $client->request('GET', '/documents/', ['type' => 'PAYROLL']);

        // Тот же браузер и та же сессия, вошёл другой сотрудник той же компании.
        $client->loginUser($colleague);
        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/');
    }

    public function testStalePageFallsBackToFirstPageKeepingFilters(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $this->persistDocument($company);
        $this->login($client, $user, $company);

        foreach (['/api/finance/documents' => '/documents/', '/api/finance/documents/operations' => '/documents/operations'] as $api => $url) {
            $client->request('GET', $api, ['type' => 'OTHER', 'page' => '5']);
            self::assertResponseIsSuccessful();
            $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
            self::assertSame(1, $data['page']);
            self::assertSame('OTHER', $data['filters']['type']);
            $client->request('GET', '/documents/resume');
            self::assertResponseRedirects($url.'?type=OTHER');
        }
    }

    public function testSavingDocumentReturnsToRememberedJournal(): void
    {
        $client = static::createClient();
        [$user, $company] = $this->prepareCompanyContext();
        $document = $this->persistDocument($company);
        $this->login($client, $user, $company);

        $client->request('GET', '/documents/', ['type' => 'OTHER']);
        // Страница документа и её запросы запомненный журнал не сбивают; уходит она на /documents/resume.
        $client->request('GET', sprintf('/documents/%s/edit', $document->getId()));
        $client->request('GET', sprintf('/api/finance/documents/%s', $document->getId()));
        $client->request('DELETE', sprintf('/api/finance/documents/%s', $document->getId()), server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'finance_documents_api')]);
        self::assertResponseStatusCodeSame(204);
        $client->request('GET', '/documents/resume');

        self::assertResponseRedirects('/documents/?type=OTHER');
    }

    private function login(KernelBrowser $client, User $user, Company $company): void
    {
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }

    private function persistDocument(Company $company): Document
    {
        $document = new Document(Uuid::uuid4()->toString(), $company);
        $document->setDate(new \DateTimeImmutable('2024-05-15'));
        $document->setType(DocumentType::OTHER);
        $document->setStatus(DocumentStatus::ACTIVE);

        $this->em()->persist($document);
        $this->em()->flush();

        return $document;
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function prepareCompanyContext(): array
    {
        $user = UserBuilder::aUser()->withIndex(random_int(1000, 9999))->asCompanyOwner()->build();
        $company = CompanyBuilder::aCompany()->withIndex(random_int(1000, 9999))->withOwner($user)->build();

        $this->em()->persist($user);
        $this->em()->persist($company);
        $this->em()->flush();

        return [$user, $company];
    }
}
