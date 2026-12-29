<?php

declare(strict_types=1);

namespace App\Tests\Functional\Settlement;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Company\Entity\Company;
use App\Settlement\Application\ConfigureSettlementBookAction;
use App\Settlement\Application\DTO\RegisterCashSettlementInput;
use App\Settlement\Application\RegisterCashSettlementAction;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class SettlementExistingSourceUiTest extends WebTestCaseBase
{
    /** @return array{KernelBrowser, Company, CashTransaction} */
    private function linkedPayment(): array
    {
        $client = static::createClient();
        $user = UserBuilder::aUser()->withIndex(9618)->build();
        $company = CompanyBuilder::aCompany()->withIndex(9618)->withOwner($user)->build();
        $party = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $cash = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withAmount('40000.00')->build();
        $date = new \DateTimeImmutable('2026-11-01');
        $cash->setOccurredAt($date)->setCounterparty($party);
        foreach ([$user, $company, $party, $cash->getMoneyAccount(), $cash] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $companyId = $company->getId();
        $actorId = $user->getId();
        $cashId = $cash->getId();
        self::assertNotNull($companyId);
        self::assertNotNull($actorId);
        self::assertNotNull($cashId);
        (static::getContainer()->get(ConfigureSettlementBookAction::class))($companyId, $actorId, $date);
        (static::getContainer()->get(RegisterCashSettlementAction::class))($companyId, $actorId, new RegisterCashSettlementInput(Uuid::uuid7()->toString(), $cashId, false, $date));
        $client->loginUser($user);
        $this->setClientSessionValue($client, 'active_company_id', $companyId);

        return [$client, $company, $cash];
    }

    public function testBlockedBulkDeleteIsRefusedWithExplanation(): void
    {
        [$client, $company, $cash] = $this->linkedPayment();
        $client->request('POST', '/api/cash/transactions/bulk-delete', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api'),
        ], json_encode(['ids' => [$cash->getId()]], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(422);
        $error = json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error'];
        self::assertSame('settlement_source_in_use', $error['code']);
        self::assertStringContainsString('Источник участвует во взаиморасчётах', $error['message']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE company_id = ? AND deleted_at IS NOT NULL', [$company->getId()]));
    }

    public function testBlockedAmountEditIsRefusedWithExplanation(): void
    {
        [$client, $company, $cash] = $this->linkedPayment();
        $client->jsonRequest('PUT', '/api/cash/transactions/'.$cash->getId(), [
            'occurred_at' => '2026-11-01', 'money_account_id' => $cash->getMoneyAccount()->getId(), 'direction' => $cash->getDirection()->value, 'amount' => '40001.00',
            'cashflow_category_id' => null, 'project_direction_id' => null, 'responsibility_center_id' => null,
            'counterparty_id' => $cash->getCounterparty()?->getId(), 'description' => $cash->getDescription(),
        ], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Источник участвует во взаиморасчётах', json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR)['error']['message']);
        self::assertSame('40000.00', $this->em()->getConnection()->fetchOne('SELECT amount FROM cash_transaction WHERE company_id = ? AND id = ?', [$company->getId(), $cash->getId()]));
    }
}
