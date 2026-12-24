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
        $client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#refunds', 'Подтвердить возврат');
        $client->request('POST', $url.'/link');
        self::assertResponseStatusCodeSame(403);
        $form = $client->request('GET', $path)->filter('#refunds form')->form();
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '900.00'], ['id' => $refund->getId()]);
        $client->submit($form);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_refund WHERE company_id = ?', [$company->getId()]));
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '1000.00'], ['id' => $refund->getId()]);
        foreach (['link', 'unlink'] as $mode) {
            $client->submit($client->request('GET', $path)->filter('#refunds form')->form());
            self::assertResponseRedirects($path.'#refunds');
            $client->followRedirect();
            self::assertSelectorTextContains('#refunds', 'link' === $mode ? 'Снять связь' : 'Подтвердить возврат');
            self::assertSame('link' === $mode ? 1 : 0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_refund WHERE company_id = ?', [$company->getId()]));
            if ('link' === $mode) {
                $client->request('GET', '/finance/cash-transactions/'.$payment->getId());
                self::assertSelectorTextContains('#refunds', 'Возвращено полностью');
                self::assertSelectorTextContains('#refunds', 'Снять связь');
                self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id = ?', [$company->getId()]));
            }
        }
    }
}
