<?php

declare(strict_types=1);

namespace App\Tests\Functional\Cash\Api;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Entity\ProjectDirection;
use App\Company\Entity\User;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Tests\Builders\Cash\CashTransactionBuilder;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyMemberBuilder;
use App\Tests\Builders\Company\CounterpartyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** Возвраты в карточке операции: подбор оплаты, связь и решение по ОПиУ. */
final class CashTransactionRefundApiTest extends WebTestCaseBase
{
    private KernelBrowser $client;
    private User $owner;
    private Company $company;
    private CashTransaction $payment;
    private CashTransaction $refund;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::createClient();
        [$this->owner, $this->company, $this->payment, $this->refund] = $this->seed(9541);
        $this->login($this->owner);
    }

    public function testPaymentIsPickedLinkedAndUnlinked(): void
    {
        for ($i = 1; $i <= 30; ++$i) {
            $this->em()->persist(CashTransactionBuilder::aCashTransaction()->withId(Uuid::uuid7()->toString())->forCompany($this->company)->withMoneyAccount($this->payment->getMoneyAccount())
                ->withOccurredAt($this->payment->getOccurredAt()->modify('-'.$i.' days'))->withAmount('1990.00')->build()->setCounterparty($this->payment->getCounterparty()));
        }
        $this->em()->flush();

        $page = $this->getJson('/refunds');
        self::assertSame([true, true, [], 1, true], [$page['visible'], $page['can_link'], $page['links'], $page['page'], $page['has_more']]);
        self::assertCount(30, $page['candidates']);
        $candidate = $page['candidates'][0];
        self::assertSame([$this->payment->getId(), $this->payment->getOccurredAt()->format('Y-m-d'), '1990.00', '1990.00', 'Хостинг'], [$candidate['id'], $candidate['occurred_at'], $candidate['amount'], $candidate['available'], $candidate['category']]);
        $last = $this->getJson('/refunds?page=2');
        self::assertSame([1, 2, false], [count($last['candidates']), $last['page'], $last['has_more']]);

        // Сумму изменили, пока пользователь сверял операции.
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '400.00'], ['id' => $this->refund->getId()]);
        $this->assertRefused('POST', '/refunds', ['original_id' => $candidate['id'], 'version' => $candidate['version']], 'domain_rule_violated');
        self::assertSame(0, $this->rowCount('cash_refund'));
        // Подтверждение показывает сумму из того же ответа, что и версию.
        $fresh = $this->getJson('/refunds');
        self::assertSame(['400.00', 'RUB'], [$fresh['amount'], $fresh['currency']]);
        self::assertNotSame($candidate['version'], $fresh['candidates'][0]['version']);
        $this->em()->getConnection()->update('cash_transaction', ['amount' => '500.00'], ['id' => $this->refund->getId()]);

        foreach ([1, 2] as $attempt) {
            $this->call('POST', '/refunds', ['original_id' => $candidate['id'], 'version' => $candidate['version']]);
            self::assertResponseStatusCodeSame(204, 'Попытка '.$attempt);
        }
        self::assertSame(1, $this->rowCount('cash_refund'));

        $linked = $this->getJson('/refunds', $this->payment);
        self::assertSame([], $linked['candidates']);
        self::assertSame([[
            'original_id' => $this->payment->getId(),
            'refund_id' => $this->refund->getId(),
            'is_original' => true,
            'occurred_at' => $this->refund->getOccurredAt()->format('Y-m-d'),
            'amount' => '500.00',
            'remaining' => '1490.00',
            'decision' => null,
            'can_review' => true,
            'can_unlink' => true,
        ]], $linked['links']);
        $back = $this->getJson('/refunds')['links'][0];
        self::assertSame([false, '1990.00', $this->payment->getOccurredAt()->format('Y-m-d')], [$back['is_original'], $back['amount'], $back['occurred_at']]);

        $this->call('DELETE', '/refunds/'.$this->payment->getId());
        self::assertResponseStatusCodeSame(204);
        self::assertSame([0, 0], [$this->rowCount('cash_refund'), $this->rowCount('documents')]);
    }

    public function testDecisionIsAppliedOnceAndProtectsLink(): void
    {
        $this->link();
        $plan = $this->getJson('/refund-pl');
        self::assertSame(['OUTFLOW', 'RUB', 'Хостинг', null, true], [$plan['direction'], $plan['currency'], $plan['pl_category'], $plan['decision'], $plan['can_decide']]);
        self::assertSame(['id' => $this->payment->getId(), 'occurred_at' => $this->payment->getOccurredAt()->format('Y-m-d'), 'amount' => '1990.00', 'document' => null], $plan['original']);
        self::assertSame([['choice' => 'exclude', 'profit_change' => '0.00'], ['choice' => 'keep', 'profit_change' => '-1990.00'], ['choice' => 'reverse', 'profit_change' => '-1490.00']], $plan['choices']);

        $this->assertRefused('POST', '/refund-pl', ['choice' => 'reverse', 'version' => 'устарела'], 'domain_rule_violated');
        self::assertSame(0, $this->rowCount('documents'));

        foreach ([1, 2] as $attempt) {
            $this->call('POST', '/refund-pl', ['choice' => 'reverse', 'version' => $plan['version']]);
            self::assertResponseStatusCodeSame(204, 'Попытка '.$attempt);
        }
        self::assertSame([2, 1], [$this->rowCount('documents'), $this->rowCount('cash_refund_pl')]);

        $decided = $this->getJson('/refund-pl');
        self::assertSame(['reverse', ['reset']], [$decided['decision'], array_column($decided['choices'], 'choice')]);
        self::assertSame('500.00', $decided['refund']['document']['amount']);
        $link = $this->getJson('/refunds')['links'][0];
        self::assertSame(['reverse', true, false], [$link['decision'], $link['can_review'], $link['can_unlink']]);
        $this->assertRefused('DELETE', '/refunds/'.$this->payment->getId(), null, 'domain_rule_violated');
        self::assertSame(1, $this->rowCount('cash_refund'));
    }

    public function testClosedPeriodAndMissingLinkAreRefused(): void
    {
        $this->assertRefused('GET', '/refund-pl', null, 'domain_rule_violated');
        $this->link();
        $version = $this->getJson('/refund-pl')['version'];
        $this->em()->getConnection()->update('companies', ['finance_lock_before' => $this->refund->getOccurredAt()->modify('+1 day')->format('Y-m-d')], ['id' => $this->company->getId()]);
        $this->em()->clear();

        $link = $this->getJson('/refunds')['links'][0];
        self::assertSame([false, false], [$link['can_review'], $link['can_unlink']]);
        $this->assertRefused('GET', '/refund-pl');
        $this->assertRefused('POST', '/refund-pl', ['choice' => 'reverse', 'version' => $version]);
        $this->assertRefused('DELETE', '/refunds/'.$this->payment->getId());
        self::assertSame([1, 0], [$this->rowCount('cash_refund'), $this->rowCount('documents')]);
    }

    public function testReaderSeesButCannotChange(): void
    {
        $this->link();
        $reader = UserBuilder::aUser()->withIndex(9542)->withRoles(['ROLE_COMPANY_USER'])->build();
        $role = new CompanyRole(Uuid::uuid7()->toString(), 'Только просмотр', ['finance' => 'read'], $this->company);
        foreach ([$reader, $role, CompanyMemberBuilder::aMember()->withCompany($this->company)->withUser($reader)->withAccessRole($role)->build()] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();
        $this->login($reader);

        $refunds = $this->getJson('/refunds');
        self::assertSame([false, false, true], [$refunds['can_link'], $refunds['links'][0]['can_unlink'], $refunds['links'][0]['can_review']]);
        $plan = $this->getJson('/refund-pl');
        self::assertFalse($plan['can_decide']);
        foreach ([
            ['POST', '/refunds', ['original_id' => $this->payment->getId(), 'version' => 'x']],
            ['DELETE', '/refunds/'.$this->payment->getId(), null],
            ['POST', '/refund-pl', ['choice' => 'reverse', 'version' => $plan['version']]],
            ['PUT', '/splits', ['rows' => [['cashflow_category_id' => Uuid::uuid7()->toString(), 'amount' => '500.00']]]],
        ] as [$method, $path, $json]) {
            $this->call($method, $path, $json);
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }
        self::assertSame([1, 0], [$this->rowCount('cash_refund'), $this->rowCount('documents')]);
    }

    public function testForeignOperationIsNotFoundAndCannotBeLinked(): void
    {
        [, , $payment, $refund] = $this->seed(9543);
        foreach ([
            ['GET', '/refunds', null],
            ['POST', '/refunds', ['original_id' => $payment->getId(), 'version' => 'x']],
            ['DELETE', '/refunds/'.$payment->getId(), null],
            ['GET', '/refund-pl', null],
            ['POST', '/refund-pl', ['choice' => 'keep', 'version' => 'x']],
            ['PUT', '/splits', ['rows' => [['cashflow_category_id' => Uuid::uuid7()->toString(), 'amount' => '500.00']]]],
        ] as [$method, $path, $json]) {
            $this->call($method, $path, $json, $refund);
            self::assertResponseStatusCodeSame(404, $method.' '.$path);
            self::assertSame('cash_transaction_not_found', $this->decode()['error']['code']);
        }
        $this->assertRefused('POST', '/refunds', ['original_id' => $payment->getId(), 'version' => 'x'], 'domain_rule_violated');
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cash_refund'));
    }

    /** @return array{User, Company, CashTransaction, CashTransaction} */
    private function seed(int $index): array
    {
        $owner = UserBuilder::aUser()->withIndex($index)->build();
        $company = CompanyBuilder::aCompany()->withIndex($index)->withOwner($owner)->build();
        $account = MoneyAccountBuilder::aMoneyAccount()->withId(Uuid::uuid7()->toString())->forCompany($company)->build();
        $party = CounterpartyBuilder::aCounterparty()->withId(Uuid::uuid7()->toString())->withCompany($company)->build();
        $project = new ProjectDirection(Uuid::uuid7()->toString(), $company, 'Проект');
        $pl = (new PLCategory(Uuid::uuid7()->toString(), $company))->setName('Хостинг')->setFlow(PLFlow::EXPENSE);
        $category = (new CashflowCategory(Uuid::uuid7()->toString(), $company))->setName('Хостинг')->setPlCategory($pl)->setAllowPlDocument(true);
        $builder = CashTransactionBuilder::aCashTransaction()->forCompany($company)->withMoneyAccount($account)->withCashflowCategory($category)->withOccurredAt(new \DateTimeImmutable('2026-07-18'));
        $payment = $builder->withId(Uuid::uuid7()->toString())->withAmount('1990.00')->build()->setCounterparty($party)->setProjectDirection($project);
        $refund = $builder->withId(Uuid::uuid7()->toString())->withDirection(CashDirection::INFLOW)->withAmount('500.00')->withOccurredAt(new \DateTimeImmutable('2026-07-20'))->build()->setCounterparty($party);
        foreach ([$owner, $company, $account, $party, $project, $pl, $category, $payment, $refund] as $entity) {
            $this->em()->persist($entity);
        }
        $this->em()->flush();

        return [$owner, $company, $payment, $refund];
    }

    private function link(): void
    {
        $this->em()->getConnection()->insert('cash_refund', ['company_id' => $this->company->getId(), 'original_id' => $this->payment->getId(), 'refund_id' => $this->refund->getId()]);
    }

    private function login(User $user): void
    {
        $this->client->loginUser($user);
        $this->setClientSessionValue($this->client, 'active_company_id', $this->company->getId());
    }

    private function rowCount(string $table): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table.' WHERE company_id = ?', [$this->company->getId()]);
    }

    /** @param array<string, mixed>|null $json */
    private function call(string $method, string $path, ?array $json = null, ?CashTransaction $tx = null): void
    {
        $this->client->request($method, '/api/cash/transactions/'.($tx ?? $this->refund)->getId().$path, server: ['HTTP_X_CSRF_TOKEN' => $this->csrfToken($this->client, 'cash_api'), 'CONTENT_TYPE' => 'application/json'], content: null === $json ? null : json_encode($json, \JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed>|null $json */
    private function assertRefused(string $method, string $path, ?array $json = null, ?string $code = null): void
    {
        $this->call($method, $path, $json);
        self::assertResponseStatusCodeSame(422, $method.' '.$path);
        if (null !== $code) {
            self::assertSame($code, $this->decode()['error']['code']);
        }
    }

    /** @return array<string, mixed> */
    private function getJson(string $path, ?CashTransaction $tx = null): array
    {
        $this->call('GET', $path, tx: $tx);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        return $this->decode();
    }

    /** @return array<string, mixed> */
    private function decode(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }
}
