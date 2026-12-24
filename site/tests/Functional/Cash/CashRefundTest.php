<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash;

use App\Cash\Enum\Transaction\CashDirection;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;

final class CashRefundTest extends WebTestCaseBase
{
    public function testConfirmationRequiresCsrfAndCanBeUndone(): void
    {
        $client = self::createClient();
        $owner = UserBuilder::aUser()->withIndex(9782)->build();
        $company = CompanyBuilder::aCompany()->withIndex(9782)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withIndex(9782)->forCompany($company)->build();
        $party = CounterpartyBuilder::aCounterparty()->withCompany($company)->build();
        $payment = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->build()->setCounterparty($party);
        $refund = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withDirection(CashDirection::INFLOW)->build()->setCounterparty($party);
        foreach ([$owner, $company, $account, $party, $payment, $refund] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $path = '/finance/cash-transactions/'.$refund->getId();
        $url = $path.'/refund/'.$payment->getId();
        $client->request('POST', $url.'/link');
        self::assertResponseStatusCodeSame(403);
        foreach (['link', 'unlink'] as $mode) {
            $token = $this->csrfToken($client, 'refund_'.$mode.'_'.$refund->getId().'_'.$payment->getId());
            $client->request('POST', $url.'/'.$mode, ['_token' => $token]);
            self::assertResponseRedirects($path.'#refunds');
            self::assertSame('link' === $mode ? 1 : 0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_refund WHERE company_id = ?', [$company->getId()]));
        }
    }
}
