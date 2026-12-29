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
        $url = '/api/cash/transactions/'.$refund->getId().'/refunds';
        $headers = ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($client, 'cash_api')];
        $read = function (string $query = '') use ($client, $url): array {
            $client->request('GET', $url.$query);
            self::assertResponseIsSuccessful();

            return json_decode((string) $client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        };
        $links = fn (): int => (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_refund WHERE company_id = ?', [$company->getId()]);

        $first = $read();
        self::assertCount(30, $first['candidates']);
        self::assertTrue($first['has_more']);
        $last = $read('?page=2');
        self::assertCount(1, $last['candidates']);
        self::assertFalse($last['has_more']);
        self::assertSame($payment->getId(), $last['candidates'][0]['id']);
        $body = ['original_id' => $payment->getId(), 'version' => $last['candidates'][0]['version']];

        $client->jsonRequest('POST', $url, $body);
        self::assertResponseStatusCodeSame(403);
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '900.00'], ['id' => $refund->getId()]);
        $client->jsonRequest('POST', $url, $body, $headers);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $links());

        $this->em()->getConnection()->update('cash_transaction', ['amount' => '1000.00'], ['id' => $refund->getId()]);
        $client->jsonRequest('POST', $url, ['version' => $read('?page=2')['candidates'][0]['version']] + $body, $headers);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(1, $links());
        $linked = $read();
        self::assertCount(0, $linked['candidates']);
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id = ?', [$company->getId()]));

        $client->jsonRequest('DELETE', $url.'/'.$payment->getId(), [], $headers);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $links());
        $unlinked = $read();
        self::assertCount(30, $unlinked['candidates']);
    }
}
