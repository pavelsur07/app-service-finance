<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Service\PaymentPlan;

use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Application\Transaction\RestoreCashTransactionsAction;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Repository\PaymentPlan\PaymentPlanMatchRepository;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Company\Entity\Company;
use App\Shared\Audit\AuditContextProvider;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\PostgresResetTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/**
 * Один плановый платёж — одно сопоставление: план, который параллельная транзакция заняла после
 * выборки кандидатов, под блокировкой не берётся — достаётся следующий кандидат.
 */
final class PaymentPlanMatchConcurrencyTest extends PostgresResetTestCase
{
    private Company $company;
    private MoneyAccount $account;
    private CashflowCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()
            ->withId(Uuid::uuid4()->toString())
            ->withEmail(Uuid::uuid4()->toString().'@example.test')
            ->build();
        $this->company = CompanyBuilder::aCompany()
            ->withId(Uuid::uuid4()->toString())
            ->withOwner($user)
            ->build();
        $this->account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, MoneyAccountType::BANK, 'Счёт', 'RUB');
        $this->account->setOpeningBalance('0');
        $this->account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $this->category = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $this->category->setName('Аренда');

        foreach ([$user, $this->company, $this->account, $this->category] as $entity) {
            $this->em->persist($entity);
        }
    }

    public function testPlanTakenConcurrentlyIsSkippedForNextCandidate(): void
    {
        $best = $this->plan('100.00');
        $next = $this->plan('101.00');
        $competitor = $this->transaction('100.00');
        $transaction = $this->transaction('100.00');
        $this->em->flush();

        $writer = DriverManager::getConnection($this->connection->getParams());
        $planRepository = new class(self::getContainer()->get(ManagerRegistry::class), $best, $competitor, $writer) extends PaymentPlanRepository {
            private bool $competed = false;

            public function __construct(ManagerRegistry $registry, private PaymentPlan $contested, private CashTransaction $competitor, private Connection $writer)
            {
                parent::__construct($registry);
            }

            public function lockIfAvailableForMatch(string $planId, string $companyId, bool $skipLocked = false): bool
            {
                // Параллельная транзакция успела сопоставить лучший план между выборкой
                // кандидатов и блокировкой.
                if (!$this->competed && $planId === $this->contested->getId()) {
                    $this->competed = true;
                    $this->writer->insert('payment_plan_match', [
                        'id' => Uuid::uuid4()->toString(),
                        'company_id' => $companyId,
                        'plan_id' => $planId,
                        'transaction_id' => $this->competitor->getId(),
                        'matched_at' => '2024-08-20 10:00:00',
                    ]);
                }

                return parent::lockIfAvailableForMatch($planId, $companyId, $skipLocked);
            }
        };

        $matcher = new PaymentPlanMatcher(
            $this->em,
            $planRepository,
            self::getContainer()->get(PaymentPlanMatchRepository::class),
            self::getContainer()->get(PaymentPlanService::class),
            self::getContainer()->get(AuditContextProvider::class),
        );

        try {
            self::assertSame($next, $this->em->wrapInTransaction(
                static fn (): ?PaymentPlan => $matcher->matchForTransaction($transaction),
            ));
        } finally {
            $writer->close();
        }

        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM payment_plan_match WHERE plan_id = :id',
            ['id' => $best->getId()],
        ));
    }

    public function testPlanWithChangedRankIsSkippedForNextCandidate(): void
    {
        $best = $this->plan('100.00');
        $next = $this->plan('101.00');
        $transaction = $this->transaction('100.00');
        $this->em->flush();
        $writer = DriverManager::getConnection($this->connection->getParams());
        $writer->executeStatement("SET lock_timeout = '250ms'");
        $repository = new class(self::getContainer()->get(ManagerRegistry::class), $best, $writer) extends PaymentPlanRepository {
            public function __construct(ManagerRegistry $registry, private readonly PaymentPlan $edited, private readonly Connection $writer)
            {
                parent::__construct($registry);
            }

            public function lockIfAvailableForMatch(string $planId, string $companyId, bool $skipLocked = false): bool
            {
                // Перед первым захватом меняем рейтинг. Перед вторым та же запись
                // проверяет, что блокировка отвергнутого кандидата уже отпущена.
                $this->writer->executeStatement(
                    'UPDATE payment_plan SET amount = 104.00 WHERE id = ? AND company_id = ?',
                    [$this->edited->getId(), $companyId],
                );

                return parent::lockIfAvailableForMatch($planId, $companyId, $skipLocked);
            }
        };
        $matcher = new PaymentPlanMatcher(
            $this->em,
            $repository,
            self::getContainer()->get(PaymentPlanMatchRepository::class),
            self::getContainer()->get(PaymentPlanService::class),
            self::getContainer()->get(AuditContextProvider::class),
        );

        try {
            self::assertSame($next, $this->em->wrapInTransaction(
                static fn (): ?PaymentPlan => $matcher->matchForTransaction($transaction),
            ));
            self::assertSame(PaymentPlanStatus::APPROVED, $best->getStatus());
        } finally {
            $writer->close();
        }
    }

    /**
     * Правка операции держит блокировку снятого плана; новый кандидат, занятый другой
     * транзакцией (календарь блокирует планы пакета по возрастанию UUID), не ждётся —
     * иначе две блокировки планов в произвольном порядке дают дедлок.
     */
    public function testRematchAfterReleaseSkipsPlanLockedElsewhere(): void
    {
        $old = $this->plan('100.00');
        $other = $this->plan('150.00');
        $transaction = $this->transaction('100.00');
        $this->em->flush();
        $matcher = self::getContainer()->get(PaymentPlanMatcher::class);
        self::assertSame($old, $this->em->wrapInTransaction(static fn (): ?PaymentPlan => $matcher->matchForTransaction($transaction)));

        $writer = DriverManager::getConnection($this->connection->getParams());
        $writer->beginTransaction();
        $writer->fetchOne('SELECT id FROM payment_plan WHERE id = ? FOR UPDATE', [$other->getId()]);
        // Ожидание блокировки вместо пропуска превратится в ошибку, а не в зависший тест.
        $this->connection->executeStatement("SET lock_timeout = '250ms'");
        try {
            $transaction->setAmount('150.00');
            $result = $this->em->wrapInTransaction(function () use ($matcher, $transaction): ?PaymentPlan {
                self::assertTrue($matcher->releaseIfStale($transaction));
                $this->em->flush();

                return $matcher->matchForTransaction($transaction, skipLockedPlans: true);
            });
        } finally {
            $this->connection->executeStatement('SET lock_timeout = 0');
            $writer->rollBack();
            $writer->close();
        }

        self::assertNull($result);
        self::assertSame(PaymentPlanStatus::PLANNED->value, $this->connection->fetchOne('SELECT status FROM payment_plan WHERE id = ?', [$old->getId()]));
        self::assertSame(PaymentPlanStatus::APPROVED->value, $this->connection->fetchOne('SELECT status FROM payment_plan WHERE id = ?', [$other->getId()]));
    }

    /**
     * Массовое восстановление сопоставляет операции заново и блокирует планы в порядке операций,
     * а не UUID плана: кандидат, занятый другой транзакцией, пропускается без ожидания — иначе
     * возможен дедлок с календарём. Остальные операции пакета сопоставляются.
     */
    public function testBulkRestoreSkipsPlanLockedElsewhere(): void
    {
        $free = $this->plan('100.00');
        $busy = $this->plan('150.00');
        $first = $this->transaction('100.00');
        $second = $this->transaction('150.00');
        $first->markDeleted(null);
        $second->markDeleted(null);
        $this->em->flush();

        $writer = DriverManager::getConnection($this->connection->getParams());
        $writer->beginTransaction();
        $writer->fetchOne('SELECT id FROM payment_plan WHERE id = ? FOR UPDATE', [$busy->getId()]);
        $this->connection->executeStatement("SET lock_timeout = '250ms'");
        try {
            self::getContainer()->get(RestoreCashTransactionsAction::class)($this->company, [(string) $first->getId(), (string) $second->getId()]);
        } finally {
            $this->connection->executeStatement('SET lock_timeout = 0');
            $writer->rollBack();
            $writer->close();
        }

        $matchOf = fn (CashTransaction $transaction): mixed => $this->connection->fetchOne('SELECT plan_id FROM payment_plan_match WHERE transaction_id = ?', [$transaction->getId()]);
        self::assertSame($free->getId(), $matchOf($first));
        self::assertFalse($matchOf($second));
        self::assertSame(PaymentPlanStatus::PAID->value, $this->connection->fetchOne('SELECT status FROM payment_plan WHERE id = ?', [$free->getId()]));
        self::assertSame(PaymentPlanStatus::APPROVED->value, $this->connection->fetchOne('SELECT status FROM payment_plan WHERE id = ?', [$busy->getId()]));
        self::assertNull($this->connection->fetchOne('SELECT deleted_at FROM cash_transaction WHERE id = ?', [$second->getId()]));
    }

    public function testDatabaseRejectsSecondMatchOfPlan(): void
    {
        $plan = $this->plan('100.00');
        $first = $this->transaction('100.00');
        $second = $this->transaction('100.00');
        $this->em->flush();

        $insert = fn (CashTransaction $transaction) => $this->connection->insert('payment_plan_match', [
            'id' => Uuid::uuid4()->toString(),
            'company_id' => $this->company->getId(),
            'plan_id' => $plan->getId(),
            'transaction_id' => $transaction->getId(),
            'matched_at' => '2024-08-20 10:00:00',
        ]);
        $insert($first);

        $this->expectException(UniqueConstraintViolationException::class);
        $insert($second);
    }

    private function plan(string $amount): PaymentPlan
    {
        $plan = new PaymentPlan(Uuid::uuid4()->toString(), $this->company, $this->category, new \DateTimeImmutable('2024-08-20'), $amount);
        $plan->setStatus(PaymentPlanStatus::APPROVED);
        $this->em->persist($plan);

        return $plan;
    }

    private function transaction(string $amount): CashTransaction
    {
        $transaction = new CashTransaction(
            Uuid::uuid4()->toString(),
            $this->company,
            $this->account,
            CashDirection::OUTFLOW,
            $amount,
            'RUB',
            new \DateTimeImmutable('2024-08-20'),
        );
        $transaction->setCashflowCategory($this->category);
        $this->em->persist($transaction);

        return $transaction;
    }
}
