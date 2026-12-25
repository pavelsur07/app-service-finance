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
        for ($i = 1; $i <= 30; ++$i) {
            $other = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)
                ->withOccurredAt($payment->getOccurredAt()->modify('+'.$i.' days'))->build()->setCounterparty($party);
            $this->em()->persist($other);
        }
        $refund->setOccurredAt($payment->getOccurredAt()->modify('+30 days'));
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
        $path = '/finance/cash-transactions/'.$refund->getId();
        $url = $path.'/refund/'.$payment->getId();
        $edit = $client->request('GET', $path.'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(30, $edit->filter('#refunds form'));
        self::assertSelectorNotExists('#dds-op-form #refunds');
        self::assertSelectorExists('#refunds a[href="'.$path.'/edit?refundPage=2#refunds"]');
        $page = $client->request('GET', $path);
        self::assertCount(30, $page->filter('#refunds form'));
        $next = $page->selectLink('Следующие оплаты')->link();
        $client->click($next);
        self::assertSelectorCount(1, '#refunds form');
        self::assertSelectorNotExists('#refunds a[rel="next"]');
        $lastPage = $path.'?refundPage=2';
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#refunds', 'Подтвердить возврат');
        $client->request('POST', $url.'/link');
        self::assertResponseStatusCodeSame(403);
        $form = $client->request('GET', $lastPage)->filter('#refunds form')->form();
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '900.00'], ['id' => $refund->getId()]);
        $client->submit($form);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_refund WHERE company_id = ?', [$company->getId()]));
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '1000.00'], ['id' => $refund->getId()]);
        foreach (['link', 'unlink'] as $mode) {
            $client->submit($client->request('GET', 'link' === $mode ? $path.'/edit?refundPage=2' : $path)->filter('#refunds form')->form());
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
