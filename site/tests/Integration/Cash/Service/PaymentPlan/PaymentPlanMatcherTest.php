<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\PaymentPlan\ReconcilePaymentPlansAction;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus as PaymentPlanStatusEnum;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use App\Cash\Infrastructure\Query\PaymentPlanReconciliationQuery;
use App\Cash\Message\ReconcilePaymentPlansMessage;
use App\Cash\MessageHandler\ReconcilePaymentPlansHandler;
use App\Cash\Repository\PaymentPlan\PaymentPlanMatchRepository;
use App\Company\Domain\Service\CounterpartyNameNormalizer;
use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Enum\CounterpartyType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

final class PaymentPlanMatcherTest extends IntegrationTestCase
{
    private PaymentPlanMatcher $matcher;
    private PaymentPlanMatchRepository $matchRepository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->matcher = self::getContainer()->get(PaymentPlanMatcher::class);
        $this->matchRepository = self::getContainer()->get(PaymentPlanMatchRepository::class);
    }

    public function testReportExcludesTransfersAndExplainsSimilarPlans(): void
    {
        [, $plan, $query, , $company] = $this->reconciliationFixture();
        $day = '2026-12-21';
        $plan->setType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::TRANSFER);
        $this->em->flush();
        self::assertSame([], $query->preview($company, $day, $day));
        $plan->setType(\App\Cash\Enum\PaymentPlan\PaymentPlanType::OUTFLOW)->setComment('Подписка 1')->setAmount('120.00');
        $this->em->flush();
        self::assertSame('Подписка 1', $query->preview($company, $day, $day)[0]->comment);
        self::assertSame([], $query->preview($company, $day, $day, true));
    }

    public function testCommandCountsLargeAmbiguityWithoutLoadingPreview(): void
    {
        [$tx, $plan, $query, , $company] = $this->reconciliationFixture();
        for ($i = 1; $i < 32; ++$i) {
            $other = new CashTransaction(Uuid::uuid7()->toString(), $tx->getCompany(), $tx->getMoneyAccount(), CashDirection::OUTFLOW, '114.00', 'USD', $tx->getOccurredAt());
            $other->setCounterparty($tx->getCounterparty());
            $other->replaceSplits([new CashTransactionSplit($other, $plan->getCashflowCategory(), '114.00', CashTransactionSplitSource::MANUAL)]);
            $this->em->persist($other);
            $another = new PaymentPlan(Uuid::uuid7()->toString(), $tx->getCompany(), $plan->getCashflowCategory(), $tx->getOccurredAt(), '114.00');
            $another->setMoneyAccount($plan->getMoneyAccount())->setCounterparty($plan->getCounterparty())->setStatus(PaymentPlanStatusEnum::PLANNED);
            $this->em->persist($another);
        }
        $this->em->flush();
        self::assertNotNull(self::$kernel);
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:cash:reconcile-payment-plans'));
        self::assertSame(0, $command->execute(['--company-id' => $company, '--from' => '2026-12-21', '--to' => '2026-12-21', '--execute' => true]));
        self::assertStringContainsString('ambiguous_pairs=1024', $command->getDisplay());
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());
        $this->expectException(\DomainException::class);
        $query->preview($company, '2026-12-21', '2026-12-21');
    }

    public function testNightlySchedulesNinetyDaysWithoutApplyingInScheduler(): void
    {
        [, $plan, , , $company] = $this->reconciliationFixture();
        $today = new \DateTimeImmutable('today');
        $plan->setPlannedAt($today);
        $this->em->flush();
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $transport);
        $transport->reset();
        self::assertNotNull(self::$kernel);
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:cash:reconcile-payment-plans'));
        self::assertSame(0, $command->execute(['--nightly' => true, '--execute' => true]));
        $messages = array_filter($transport->getSent(), static fn ($e) => ($m = $e->getMessage()) instanceof ReconcilePaymentPlansMessage && $m->companyId === $company);
        self::assertCount(1, $messages);
        $message = array_values($messages)[0]->getMessage();
        self::assertInstanceOf(ReconcilePaymentPlansMessage::class, $message);
        self::assertSame($today->modify('-89 days')->format('Y-m-d'), $message->from);
        self::assertSame($today->format('Y-m-d'), $message->to);
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());
    }

    public function testCommandDefaultsToPreviewAndOnlyExecutesExplicitly(): void
    {
        [, $plan, , , $company] = $this->reconciliationFixture();
        self::assertNotNull(self::$kernel);
        $command = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel))->find('app:cash:reconcile-payment-plans'));
        $args = ['--company-id' => $company, '--from' => '2026-12-21', '--to' => '2026-12-21'];
        self::assertSame(0, $command->execute($args));
        self::assertStringContainsString('exact=1', $command->getDisplay());
        self::assertSame(2, $command->execute($args + ['--dry-run' => true, '--execute' => true]));
        self::assertSame(2, $command->execute(['--execute' => true]));
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());
        self::assertSame(0, $command->execute($args + ['--execute' => true]));
        self::assertSame(PaymentPlanStatusEnum::PAID, $plan->getStatus());
    }

    public function testNewPlanAndImportedSplitScheduleScopedReconciliation(): void
    {
        [$tx, $plan] = $this->usdFixture('USD', true);
        $company = (string) $tx->getCompany()->getId();
        $transport = self::getContainer()->get('messenger.transport.async_pipeline');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $transport);
        $messages = static fn (): array => array_values(array_filter(array_map(static fn ($e) => $e->getMessage(), $transport->getSent()), static fn ($m) => $m instanceof ReconcilePaymentPlansMessage));
        self::assertContains($plan->getId(), $messages()[0]->ids);
        $transport->reset();
        $party = new Counterparty(Uuid::uuid7()->toString(), $tx->getCompany(), (new CounterpartyNameNormalizer())->normalize('Party'), CounterpartyType::LEGAL_ENTITY);
        $this->em->persist($party);
        $plan->setCounterparty($party);
        $tx->setCounterparty($party);
        $this->em->flush();
        self::assertContains($plan->getId(), $messages()[0]->ids);
        $transport->reset();
        $tx->setImportSource('test');
        $tx->replaceSplits([new CashTransactionSplit($tx, $plan->getCashflowCategory(), '114.00', CashTransactionSplitSource::IMPORT)]);
        $this->em->flush();
        self::assertCount(1, $messages());
        $message = $messages()[0];
        self::assertSame($company, $message->companyId);
        self::assertContains($tx->getId(), $message->ids);
        $handler = self::getContainer()->get(ReconcilePaymentPlansHandler::class);
        $handler(new ReconcilePaymentPlansMessage($company, $message->from, $message->to, $message->ids));
        self::assertSame(PaymentPlanStatusEnum::PAID, $plan->getStatus());
    }

    public function testTwoFactsCannotAutoPayOnePlanAndExcludedFactsDoNotCount(): void
    {
        [$tx, $plan, $query, $action, $company] = $this->reconciliationFixture();
        $day = '2026-12-21';
        $other = new CashTransaction(Uuid::uuid7()->toString(), $tx->getCompany(), $tx->getMoneyAccount(), CashDirection::OUTFLOW, '114.00', 'USD', $tx->getOccurredAt());
        $other->setCounterparty($tx->getCounterparty());
        $other->setCashflowCategory($plan->getCashflowCategory());
        $other->replaceSplits([new CashTransactionSplit($other, $plan->getCashflowCategory(), '114.00', CashTransactionSplitSource::MANUAL)]);
        $this->em->persist($other);
        $this->em->flush();
        self::assertSame(['ambiguous', 'ambiguous'], array_column($query->preview($company, $day, $day), 'kind'));
        self::assertSame(0, $action->automatic($company, $day, $day));

        $other->setIsTransfer(true);
        $tx->markDeleted(null);
        $this->em->flush();
        self::assertSame('missing', $query->preview($company, $day, $day)[0]->kind);
        $plan->setStatus(PaymentPlanStatusEnum::PAID);
        $this->em->flush();
        self::assertSame([], $query->preview($company, $day, $day));
    }

    public function testMissingCounterpartyNeverAutoPays(): void
    {
        [$tx, $plan, $query, $action, $company] = $this->reconciliationFixture();
        $day = '2026-12-21';
        $plan->setCounterparty(null);
        $tx->setCounterparty(null);
        $this->em->flush();
        self::assertSame('probable', $query->preview($company, $day, $day)[0]->kind);
        self::assertSame(0, $action->automatic($company, $day, $day));
        $plan->setAmount('120.01');
        $this->em->flush();
        self::assertSame('missing', $query->preview($company, $day, $day)[0]->kind);
    }

    public function testConcurrentRunIsSerializedOnlyForSameCompany(): void
    {
        [, , , $action, $company] = $this->reconciliationFixture();
        $worker = \Doctrine\DBAL\DriverManager::getConnection($this->connection->getParams());
        $this->connection->beginTransaction();
        try {
            self::assertSame(1, $action->automatic($company, '2026-12-21', '2026-12-21'));
            $sql = 'SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))';
            self::assertFalse($worker->fetchOne($sql, ['payment-reconciliation/'.$company]));
            self::assertTrue($worker->fetchOne($sql, ['payment-reconciliation/'.Uuid::uuid7()]));
        } finally {
            $this->connection->rollBack();
            $worker->close();
        }
    }

    public function testReconcileUsdOnceWithoutChangingCash(): void
    {
        [$tx, $plan, $query, $action, $company] = $this->reconciliationFixture();
        $rows = $query->preview($company, '2026-12-21', '2026-12-21');
        self::assertCount(1, $rows);
        self::assertSame('exact', $rows[0]->kind);
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());
        self::assertSame(1, $action->automatic($company, '2026-12-21', '2026-12-21'));
        self::assertSame(0, $action->automatic($company, '2026-12-21', '2026-12-21'));
        self::assertSame(PaymentPlanStatusEnum::PAID, $plan->getStatus());
        self::assertSame('114.00', $tx->getAmount());
        self::assertSame($plan, $this->matchRepository->findOneByTransactionAndCompanyId($tx, $company)?->getPlan());
    }

    public function testAmbiguityOutsidePeriodAndPersistentRejection(): void
    {
        [$tx, $plan, $query, $action, $company] = $this->reconciliationFixture();
        $other = new PaymentPlan(Uuid::uuid7()->toString(), $tx->getCompany(), $plan->getCashflowCategory(), new \DateTimeImmutable('2026-12-22'), '114.00');
        $other->setMoneyAccount($plan->getMoneyAccount())->setCounterparty($plan->getCounterparty())->setStatus(PaymentPlanStatusEnum::PLANNED);
        $this->em->persist($other);
        $this->em->flush();
        $day = '2026-12-21';
        $row = $query->preview($company, $day, $day)[0];
        self::assertSame('ambiguous', $row->kind);
        self::assertSame(0, $action->automatic($company, $day, $day));
        self::assertSame(0, $action->decide(Uuid::uuid7()->toString(), $day, $day, [$row->key => 'confirm']));
        self::assertSame(1, $action->decide($company, $day, $day, [$row->key => 'reject']));
        self::assertSame('missing', $query->preview($company, $day, $day)[0]->kind);
        self::assertSame($other, $this->match($tx));
    }

    public function testProbableNeedsFreshExplicitConfirmation(): void
    {
        [$tx, $plan, $query, $action, $company] = $this->reconciliationFixture();
        $day = '2026-12-21';
        $key = $query->preview($company, $day, $day)[0]->key;
        $plan->setAmount('120.00');
        $this->em->flush();
        self::assertSame(0, $action->decide($company, $day, $day, [$key => 'confirm']));
        self::assertSame(0, $action->automatic($company, $day, $day));
        $row = $query->preview($company, $day, $day)[0];
        self::assertSame('probable', $row->kind);
        self::assertSame(0, $action->decide($company, $day, $day, [$row->key => 'confirm', $key => 'reject'], Uuid::uuid7()->toString()));
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());
        self::assertSame(1, $action->decide($company, $day, $day, [$row->key => 'confirm']));
        self::assertSame(PaymentPlanStatusEnum::PAID, $plan->getStatus());
    }

    /** @return array{CashTransaction, PaymentPlan, PaymentPlanReconciliationQuery, ReconcilePaymentPlansAction, string} */
    private function reconciliationFixture(): array
    {
        [$tx, $plan] = $this->usdFixture('USD', true);
        $party = new Counterparty(Uuid::uuid7()->toString(), $tx->getCompany(), (new CounterpartyNameNormalizer())->normalize('Party'), CounterpartyType::LEGAL_ENTITY);
        $this->em->persist($party);
        $tx->setCounterparty($party);
        $plan->setCounterparty($party);
        $tx->replaceSplits([new CashTransactionSplit($tx, $plan->getCashflowCategory(), '114.00', CashTransactionSplitSource::MANUAL)]);
        $this->em->flush();

        $query = new PaymentPlanReconciliationQuery($this->em->getConnection());

        return [$tx, $plan, $query, new ReconcilePaymentPlansAction($this->em, $query, $this->matcher), (string) $tx->getCompany()->getId()];
    }

    public function testDoesNotMatchPlansFromAnotherCompany(): void
    {
        // Company A
        $userA = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('a@example.test')
            ->build();

        $companyA = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($userA)
            ->withName('Company A')
            ->build();

        // Company B
        $userB = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('b@example.test')
            ->build();

        $companyB = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($userB)
            ->withName('Company B')
            ->build();

        $this->em->persist($userA);
        $this->em->persist($companyA);
        $this->em->persist($userB);
        $this->em->persist($companyB);

        // Context A
        $accountA = new MoneyAccount(Uuid::uuid4()->toString(), $companyA, MoneyAccountType::BANK, 'A Account', 'RUB');
        $accountA->setOpeningBalance('0');
        $accountA->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));

        $categoryA = new CashflowCategory(Uuid::uuid4()->toString(), $companyA);
        $categoryA->setName('A Category');

        $counterpartyA = new Counterparty(Uuid::uuid4()->toString(), $companyA, (new CounterpartyNameNormalizer())->normalize('A Counterparty'), CounterpartyType::LEGAL_ENTITY);

        $this->em->persist($accountA);
        $this->em->persist($categoryA);
        $this->em->persist($counterpartyA);

        // Context B
        $categoryB = new CashflowCategory(Uuid::uuid4()->toString(), $companyB);
        $categoryB->setName('B Category');

        $counterpartyB = new Counterparty(Uuid::uuid4()->toString(), $companyB, (new CounterpartyNameNormalizer())->normalize('B Counterparty'), CounterpartyType::LEGAL_ENTITY);

        $this->em->persist($categoryB);
        $this->em->persist($counterpartyB);

        // Transaction in A
        $txDate = new \DateTimeImmutable('2024-08-20');
        $transactionA = new CashTransaction(
            Uuid::uuid4()->toString(),
            $companyA,
            $accountA,
            CashDirection::OUTFLOW,
            '75.00',
            'RUB',
            $txDate
        );
        $transactionA->setCashflowCategory($categoryA);
        $transactionA->setCounterparty($counterpartyA);

        $this->em->persist($transactionA);

        // Plan in B (same date/amount, but другой company) – НЕ должен матчиться
        $planB = new PaymentPlan(Uuid::uuid4()->toString(), $companyB, $categoryB, $txDate, '75.00');
        $planB->setStatus(PaymentPlanStatusEnum::APPROVED);
        $planB->setCounterparty($counterpartyB);

        $this->em->persist($planB);

        $this->em->flush();
        $this->em->clear();

        /** @var CashTransaction $transactionFromDb */
        $transactionFromDb = $this->em->getRepository(CashTransaction::class)->find($transactionA->getId());
        self::assertNotNull($transactionFromDb);

        $result = $this->match($transactionFromDb);

        self::assertNull($result);
        self::assertNull($this->matchRepository->findOneByTransactionAndCompanyId($transactionFromDb, (string) $transactionFromDb->getCompany()->getId()));
    }

    public function testDoesNotMatchCurrencylessPlanToNonRubTransaction(): void
    {
        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail('payment-plan-currency@example.test')
            ->build();
        $company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->withName('Payment plan currency company')
            ->build();
        $account = new MoneyAccount(
            Uuid::uuid4()->toString(),
            $company,
            MoneyAccountType::BANK,
            'USD account',
            'USD',
        );
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName('Payments');
        $occurredAt = new \DateTimeImmutable('2024-08-20');
        $transaction = new CashTransaction(
            Uuid::uuid4()->toString(),
            $company,
            $account,
            CashDirection::OUTFLOW,
            '75.00',
            'USD',
            $occurredAt,
        );
        $transaction->setCashflowCategory($category);
        $plan = new PaymentPlan(Uuid::uuid4()->toString(), $company, $category, $occurredAt, '75.00');
        $plan->setStatus(PaymentPlanStatusEnum::APPROVED);

        foreach ([$user, $company, $account, $category, $transaction, $plan] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        self::assertNull($this->match($transaction));
        self::assertNull($this->matchRepository->findOneByTransactionAndCompanyId($transaction, (string) $transaction->getCompany()->getId()));
        self::assertSame(PaymentPlanStatusEnum::APPROVED, $plan->getStatus());
    }

    /**
     * Допуск — «разница больше 5% от плана — не сопоставлять». Во float
     * 5.03 / 100.60 давало 0.0500…01 > 0.05, и план ровно на границе
     * отбрасывался; в минорных единицах граница точная.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function tolerance5PercentProvider(): iterable
    {
        yield 'ровно 5% — сопоставляется' => ['105.63', true];
        yield 'на копейку больше 5% — нет' => ['105.64', false];
        yield 'ровно 5% вниз — сопоставляется' => ['95.57', true];
        yield 'на копейку меньше −5% — нет' => ['95.56', false];
    }

    #[DataProvider('tolerance5PercentProvider')]
    public function testFivePercentToleranceBoundaryIsExact(string $transactionAmount, bool $matches): void
    {
        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('payment-plan-tolerance@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->withName('Tolerance company')->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::BANK, 'RUB account', 'RUB');
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName('Payments');
        $occurredAt = new \DateTimeImmutable('2024-08-20');
        $transaction = new CashTransaction(Uuid::uuid4()->toString(), $company, $account, CashDirection::OUTFLOW, $transactionAmount, 'RUB', $occurredAt);
        $transaction->setCashflowCategory($category);
        $plan = new PaymentPlan(Uuid::uuid4()->toString(), $company, $category, $occurredAt, '100.60');
        $plan->setStatus(PaymentPlanStatusEnum::APPROVED);

        foreach ([$user, $company, $account, $category, $transaction, $plan] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $result = $this->match($transaction);

        if ($matches) {
            self::assertSame($plan->getId(), $result?->getId());

            // Матчер только persist(): сохраняет вызывающий Action (AddCashTransactionAction).
            $this->em->flush();
            $planId = (string) $plan->getId();
            $this->em->clear();
            self::assertSame(PaymentPlanStatusEnum::PAID, $this->em->find(PaymentPlan::class, $planId)?->getStatus());
        } else {
            self::assertNull($result);
        }
    }

    /**
     * Валюта факта и плана должна совпадать; сумма сравнивается в минорных единицах этой валюты,
     * курсы не пересчитываются.
     *
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function currencyProvider(): iterable
    {
        yield 'USD-план на том же USD-счёте' => ['USD', true, true];
        yield 'USD-план без счёта' => ['USD', false, true];
        yield 'EUR-план без счёта к USD-операции — нет' => ['EUR', false, false];
    }

    #[DataProvider('currencyProvider')]
    public function testMatchesPlanOnlyInSameCurrency(string $planCurrency, bool $planOnAccount, bool $matches): void
    {
        [$transaction, $plan] = $this->usdFixture($planCurrency, $planOnAccount);

        $result = $this->match($transaction);

        if (!$matches) {
            self::assertNull($result);
            self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());

            return;
        }
        self::assertSame($plan->getId(), $result?->getId());
        $this->em->flush();
        $planId = (string) $plan->getId();
        $this->em->clear();
        self::assertSame(PaymentPlanStatusEnum::PAID, $this->em->find(PaymentPlan::class, $planId)?->getStatus());
    }

    public function testConfirmedMatchKeepsSevenDayToleranceOnCorrection(): void
    {
        [$tx, $plan, $query, $action, $company] = $this->reconciliationFixture();
        $day = '2026-12-21';
        $tx->setOccurredAt(new \DateTimeImmutable('2026-12-16'));
        $this->em->flush();
        $key = $query->preview($company, $day, $day)[0]->key;
        self::assertSame(1, $action->decide($company, $day, $day, [$key => 'confirm']));
        $tx->setAmount('114.01');
        $tx->replaceSplits([new CashTransactionSplit($tx, $plan->getCashflowCategory(), '114.01', CashTransactionSplitSource::MANUAL)]);
        self::assertFalse($this->em->wrapInTransaction(fn (): bool => $this->matcher->releaseIfStale($tx)));
        self::assertSame(PaymentPlanStatusEnum::PAID, $plan->getStatus());
        $tx->setOccurredAt(new \DateTimeImmutable('2026-12-13'));
        self::assertTrue($this->em->wrapInTransaction(fn (): bool => $this->matcher->releaseIfStale($tx)));
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus());
    }

    public function testReleaseIfStaleKeepsMatchThatStillFits(): void
    {
        [$transaction, $plan] = $this->usdFixture('USD', true);
        self::assertNotNull($this->match($transaction));
        $this->em->flush();

        $transaction->setDescription('Подписка');
        $released = $this->em->wrapInTransaction(fn (): bool => $this->matcher->releaseIfStale($transaction));

        self::assertFalse($released);
        self::assertSame(PaymentPlanStatusEnum::PAID, $plan->getStatus());
        self::assertNotNull($this->matchRepository->findOneByTransactionAndCompanyId($transaction, (string) $transaction->getCompany()->getId()));
    }

    public function testReleaseIfStaleUnmatchesAndReopensPlan(): void
    {
        [$transaction, $plan] = $this->usdFixture('USD', true);
        self::assertNotNull($this->match($transaction));
        $this->em->flush();

        $transaction->setDirection(CashDirection::INFLOW);
        $this->em->wrapInTransaction(function () use ($transaction): void {
            self::assertTrue($this->matcher->releaseIfStale($transaction));
            $this->em->flush();
        });

        $companyId = (string) $transaction->getCompany()->getId();
        self::assertNull($this->matchRepository->findOneByTransactionAndCompanyId($transaction, $companyId));
        self::assertSame(PaymentPlanStatusEnum::PLANNED, $plan->getStatus(), 'Связь снята — план снова ждёт оплату.');
        $audit = $this->em->getConnection()->fetchFirstColumn(
            "SELECT diff FROM audit_log WHERE company_id = ? AND entity_id = ? AND diff::text LIKE '%paymentPlanMatch%'",
            [$companyId, $transaction->getId()],
        );
        self::assertCount(1, $audit);
        self::assertSame([
            'paymentPlanMatch' => ['before' => (string) $plan->getId(), 'after' => null],
            'paymentPlanStatus' => ['PAID', 'PLANNED'],
        ], json_decode((string) $audit[0], true, 512, \JSON_THROW_ON_ERROR));
    }

    /**
     * Расход 114 USD на USD-счёте 21.12 и план-расход той же даты.
     *
     * @return array{CashTransaction, PaymentPlan}
     */
    private function usdFixture(string $planCurrency, bool $planOnAccount): array
    {
        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail(Uuid::uuid4()->toString().'@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->withName('FX match company')->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $company, MoneyAccountType::EWALLET, 'USD wallet', 'USD');
        $category = new CashflowCategory(Uuid::uuid4()->toString(), $company);
        $category->setName('Подписки');
        $occurredAt = new \DateTimeImmutable('2026-12-21');
        $transaction = new CashTransaction(Uuid::uuid4()->toString(), $company, $account, CashDirection::OUTFLOW, '114.00', 'USD', $occurredAt);
        $transaction->setCashflowCategory($category);
        $plan = new PaymentPlan(Uuid::uuid4()->toString(), $company, $category, $occurredAt, '114.00');
        $plan->setStatus(PaymentPlanStatusEnum::PLANNED);
        if ($planOnAccount) {
            $plan->setMoneyAccount($account);
        } else {
            $plan->setUnassignedCurrency($planCurrency);
        }

        foreach ([$user, $company, $account, $category, $transaction, $plan] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        return [$transaction, $plan];
    }

    /**
     * Сопоставление берёт план под блокировкой: как в AddCashTransactionAction — в транзакции.
     */
    private function match(CashTransaction $transaction): ?PaymentPlan
    {
        return $this->em->wrapInTransaction(fn (): ?PaymentPlan => $this->matcher->matchForTransaction($transaction));
    }
}
