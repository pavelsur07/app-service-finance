<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;

final class CashTransactionResponsibilityCenterApiTest extends WebTestCaseBase
{
    public function testAllocationGeneralRemainsAvailableInBothCashForms(): void
    {
        $client = static::createClient();
        [$user, $company, , $project] = $this->seedCompanyGraph();
        $general = $this->em()->find(ProjectDirection::class, '44444444-4444-4444-4444-000000007621');
        self::assertInstanceOf(ProjectDirection::class, $general);
        $project->setParent($general);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        foreach (['transactions', 'auto-rules'] as $path) {
            $client->request('GET', '/api/cash/'.$path.'/form');
            self::assertResponseIsSuccessful();
            $response = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
            self::assertFalse(array_column(($response['options'] ?? $response)['projects'], 'disabled', 'id')[$general->getId()]);
        }
    }

    public function testAllocationGroupCannotBeCreated(): void
    {
        $client = static::createClient();
        [$user, $company, $account, $project, $center] = $this->seedCompanyGraph();
        $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project));
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->jsonRequest('POST', '/api/cash/transactions', [
            'idempotency_key' => Uuid::uuid7()->toString(),
        ] + $this->values((string) $account->getId(), '1000', (string) $project->getId(), $center->getId()), ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('конкретный проект', json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']['message']);
    }

    public function testAllocationGroupCannotReplaceProject(): void
    {
        $client = static::createClient();
        [$user, $company, $account, $project, $center] = $this->seedCompanyGraph();
        $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project));
        $tx = new CashTransaction(Uuid::uuid7()->toString(), $company, $account, CashDirection::OUTFLOW, '1000', 'RUB', new \DateTimeImmutable('2026-07-18'));
        $this->em()->persist($tx);
        $this->em()->flush();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $client->jsonRequest('PUT', '/api/cash/transactions/'.$tx->getId(), $this->values((string) $account->getId(), '1001', (string) $project->getId(), $center->getId()), ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testManualCreateAcceptsAllowedProjectAndResponsibilityCenterPair(): void
    {
        $client = static::createClient();

        [$user, $company, $account, $project, $center] = $this->seedCompanyGraph();
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $client->jsonRequest('POST', '/api/cash/transactions', [
            'idempotency_key' => Uuid::uuid7()->toString(),
        ] + $this->values((string) $account->getId(), '1000', (string) $project->getId(), (string) $center->getId()), ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(201, (string) $client->getResponse()->getContent());

        $saved = $this->em()->getRepository(CashTransaction::class)->findOneBy(['company' => $company]);
        self::assertInstanceOf(CashTransaction::class, $saved);
        self::assertSame($project->getId(), $saved->getProjectDirection()?->getId());
        self::assertSame($center->getId(), $saved->getResponsibilityCenterId());
    }

    public function testManualEditPreservesArchivedCurrentResponsibilityCenter(): void
    {
        $client = static::createClient();

        [$user, $company, $account, $project, $center] = $this->seedCompanyGraph();
        $this->em()->persist((new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Дочерний'))->setParent($project));
        $center->archive();
        $tx = new CashTransaction(
            '66666666-6666-6666-8666-000000007621',
            $company,
            $account,
            CashDirection::OUTFLOW,
            '1000',
            'RUB',
            new \DateTimeImmutable('2026-07-18'),
        );
        $tx
            ->setProjectDirection($project)
            ->setResponsibilityCenterId($center->getId());
        $this->em()->persist($tx);
        $this->em()->flush();

        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        $client->jsonRequest(
            'PUT',
            '/api/cash/transactions/'.$tx->getId(),
            $this->values((string) $account->getId(), '1001', (string) $project->getId(), (string) $center->getId()),
            ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')],
        );
        self::assertResponseStatusCodeSame(204, (string) $client->getResponse()->getContent());

        $this->em()->clear();
        $saved = $this->em()->find(CashTransaction::class, $tx->getId());
        self::assertInstanceOf(CashTransaction::class, $saved);
        self::assertSame('1001.00', $saved->getAmount());
        self::assertSame($project->getId(), $saved->getProjectDirection()?->getId());
        self::assertSame($center->getId(), $saved->getResponsibilityCenterId());
    }

    /** @return array<string, string|null> */
    private function values(string $accountId, string $amount, string $projectId, string $centerId): array
    {
        return [
            'occurred_at' => '2026-07-18', 'money_account_id' => $accountId, 'direction' => 'OUTFLOW', 'amount' => $amount,
            'cashflow_category_id' => null, 'project_direction_id' => $projectId, 'responsibility_center_id' => $centerId,
            'counterparty_id' => null, 'description' => null,
        ];
    }

    /**
     * @return array{0: \App\Company\Entity\User, 1: \App\Company\Entity\Company, 2: \App\Cash\Entity\Accounts\MoneyAccount, 3: ProjectDirection, 4: FinancialResponsibilityCenter}
     */
    private function seedCompanyGraph(): array
    {
        $user = UserBuilder::aUser()->withIndex(7621)->build();
        $company = CompanyBuilder::aCompany()->withIndex(7621)->withOwner($user)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()
            ->withId('33333333-3333-3333-3333-000000007621')
            ->forCompany($company)
            ->build();
        $systemProject = new ProjectDirection(
            '44444444-4444-4444-4444-000000007621',
            $company,
            'Общий',
            ProjectDirection::CODE_GENERAL,
        );
        $systemCenter = new FinancialResponsibilityCenter(
            (string) $company->getId(),
            FinancialResponsibilityCenter::CODE_GENERAL,
            FinancialResponsibilityCenter::NAME_GENERAL,
        );
        $project = new ProjectDirection(
            '55555555-5555-5555-5555-000000007621',
            $company,
            'Продажа компьютеров',
        );
        $center = new FinancialResponsibilityCenter((string) $company->getId(), 'CFO_KRD', 'Краснодар');

        foreach ([$user, $company, $account, $systemProject, $systemCenter, $project, $center] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $systemProject, $systemCenter));
        $this->em()->persist(new FinancialResponsibilityCenterProject((string) $company->getId(), $project, $center));
        $this->em()->flush();

        return [$user, $company, $account, $project, $center];
    }
}
