<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared;

use App\Catalog\Entity\ProductImport;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyInvite;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\Counterparty;
use App\Company\Entity\User;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Loan\Entity\Loan;
use App\Loan\Entity\LoanPaymentSchedule;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyInviteBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Сущность чужой компании недоступна по прямому id: GET отвечает 404, POST с валидным
 * CSRF-токеном не меняет запись. Страхует переход контроллеров с `find($id)` и
 * Entity value resolver на загрузку с `companyId`.
 */
final class CrossCompanyEntityAccessTest extends WebTestCaseBase
{
    private KernelBrowser $client;
    private Company $own;
    private Company $foreign;
    private User $foreignOwner;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        [$owner, $this->own] = $this->company('cross-company-a@example.test');
        [$this->foreignOwner, $this->foreign] = $this->company('cross-company-b@example.test');
        $this->client->loginUser($owner);
        $this->setClientSessionValue($this->client, 'active_company_id', (string) $this->own->getId());
    }

    public function testForeignLoanPagesAreNotFound(): void
    {
        [$loan, $item] = $this->foreignLoanWithItem();

        foreach ([
            sprintf('/loans/%s/edit', $loan->getId()),
            sprintf('/loans/%s/schedule', $loan->getId()),
            sprintf('/loans/%s/schedule/add', $loan->getId()),
            sprintf('/loans/%s/schedule/upload', $loan->getId()),
            sprintf('/loans/%s/schedule/%s/edit', $loan->getId(), $item->getId()),
        ] as $uri) {
            $this->client->request('GET', $uri);
            self::assertResponseStatusCodeSame(404, $uri);
        }
    }

    public function testForeignLoanScheduleItemIsNotDeletedNorConverted(): void
    {
        [$loan, $item] = $this->foreignLoanWithItem();
        $itemId = $item->getId();

        $this->client->request('POST', sprintf('/loans/%s/schedule/%s/delete', $loan->getId(), $itemId), [
            '_token' => $this->csrfToken($this->client, 'loan_schedule_delete_'.$itemId),
        ]);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', sprintf('/loans/%s/schedule/%s/create-document', $loan->getId(), $itemId), [
            '_token' => $this->csrfToken($this->client, 'loan_schedule_create_document_'.$itemId),
        ]);
        self::assertResponseStatusCodeSame(404);

        $this->em()->clear();
        self::assertNotNull($this->em()->find(LoanPaymentSchedule::class, $itemId));
    }

    public function testForeignDocumentIsNotFoundAndNotDeleted(): void
    {
        $document = new Document(Uuid::uuid7()->toString(), $this->foreign);
        $this->persist($document);
        $id = $document->getId();

        foreach (['/documents/%s', '/documents/%s/edit', '/documents/%s/copy', '/documents/%s/json'] as $pattern) {
            $uri = sprintf($pattern, $id);
            $this->client->request('GET', $uri);
            self::assertResponseStatusCodeSame(404, $uri);
        }

        $this->client->request('DELETE', sprintf('/api/finance/documents/%s', $id), server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')]);
        self::assertResponseStatusCodeSame(404);

        $this->em()->clear();
        $stored = $this->em()->find(Document::class, $id);
        self::assertInstanceOf(Document::class, $stored);
        self::assertFalse($stored->isDeleted());
    }

    public function testForeignPlCategoryIsNotFoundAndNotDeleted(): void
    {
        $category = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid7()->toString())->forCompany($this->foreign)->build();
        $this->persist($category);
        $id = $category->getId();

        $this->client->request('GET', sprintf('/pl-categories/%s/edit', $id));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('DELETE', '/api/finance/pl-categories/'.$id, server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'finance_documents_api')]);
        self::assertResponseStatusCodeSame(404);

        $this->em()->clear();
        self::assertNotNull($this->em()->find(PLCategory::class, $id));
    }

    public function testForeignCounterpartyIsNotFoundAndNotArchived(): void
    {
        $counterparty = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($this->foreign)->build();
        $this->persist($counterparty);
        $id = $counterparty->getId();

        $this->client->request('GET', sprintf('/counterparties/%s/edit', $id));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', sprintf('/api/counterparties/%s/archive', $id), server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'counterparties_api')]);
        self::assertResponseStatusCodeSame(404);

        $this->em()->clear();
        $stored = $this->em()->find(Counterparty::class, $id);
        self::assertInstanceOf(Counterparty::class, $stored);
        self::assertFalse($stored->isArchived());
    }

    public function testForeignCompanyRoleIsNotEditableNorDeletable(): void
    {
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Чужой шаблон', [], $this->foreign);
        $this->persist($role);
        $id = $role->getId();

        $this->client->request('POST', sprintf('/company/roles/%s/delete', $id), [
            '_token' => $this->csrfToken($this->client, 'delete_role_'.$id),
        ]);
        self::assertResponseRedirects('/company/roles');

        $this->client->request('GET', sprintf('/company/roles/%s/edit', $id));
        self::assertResponseRedirects('/company/roles');

        $this->em()->clear();
        $stored = $this->em()->find(CompanyRole::class, $id);
        self::assertInstanceOf(CompanyRole::class, $stored);
        self::assertSame('Чужой шаблон', $stored->getName());
    }

    public function testForeignInviteIsNotRevoked(): void
    {
        $invite = CompanyInviteBuilder::anInvite()
            ->withId(Uuid::uuid7()->toString())
            ->withCompany($this->foreign)
            ->withCreatedBy($this->foreignOwner)
            ->withEmail('invitee@example.test')
            ->withPending()
            ->build();
        $this->persist($invite);
        $id = $invite->getId();

        $this->client->request('POST', sprintf('/company/invites/%s/revoke', $id), [
            '_token' => $this->csrfToken($this->client, 'invite_revoke_'.$id),
        ]);
        self::assertResponseStatusCodeSame(404);

        $this->em()->clear();
        $stored = $this->em()->find(CompanyInvite::class, $id);
        self::assertInstanceOf(CompanyInvite::class, $stored);
        self::assertNull($stored->getRevokedAt());
    }

    public function testForeignProductImportStatusIsNotFound(): void
    {
        $import = new ProductImport(Uuid::uuid7()->toString(), (string) $this->foreign->getId(), 'imports/foreign.xlsx', 'foreign.xlsx');
        $this->persist($import);

        $this->client->request('GET', sprintf('/catalog/products/import/%s', $import->getId()));
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', sprintf('/api/catalog/products/import/%s/status', $import->getId()));
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array{Loan, LoanPaymentSchedule} */
    private function foreignLoanWithItem(): array
    {
        $loan = new Loan($this->foreign, 'Чужой займ', '1000.00', new \DateTimeImmutable('2026-01-10'));
        $item = new LoanPaymentSchedule($loan, new \DateTimeImmutable('2026-02-10'), '100.00', '90.00', '10.00', '0.00');
        $this->em()->persist($loan);
        $this->persist($item);

        return [$loan, $item];
    }

    private function persist(object $entity): void
    {
        $this->em()->persist($entity);
        $this->em()->flush();
    }

    /** @return array{User, Company} */
    private function company(string $email): array
    {
        $owner = UserBuilder::aUser()->withId(Uuid::uuid7()->toString())->withEmail($email)->withRoles(['ROLE_COMPANY_OWNER'])->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid7()->toString())->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();

        return [$owner, $company];
    }
}
