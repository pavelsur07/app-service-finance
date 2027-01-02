<?php

declare(strict_types=1);

namespace App\Tests\Integration\Cash\Application;

use App\Analytics\Infrastructure\Cache\SnapshotCacheInvalidator;
use App\Cash\Application\AddCashTransactionAction;
use App\Cash\Application\CreateCashTransactionByKeyAction;
use App\Cash\Application\Document\CreateDocumentFromTransactionAction;
use App\Cash\Application\DTO\CashTransactionDTO;
use App\Cash\Application\Service\Transaction\CashTransactionEntryFingerprint;
use App\Cash\Application\Transaction\DeleteCashTransactionAction;
use App\Cash\Application\Transaction\RestoreCashTransactionAction;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\PaymentPlan\PaymentPlanMatch;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Accounts\MoneyAccountType;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\CashTransactionAlreadySavedException;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Company\Entity\FinancialResponsibilityCenter;
use App\Company\Entity\FinancialResponsibilityCenterProject;
use App\Company\Entity\ProjectDirection;
use App\Company\Enum\TaxRegime;
use App\Company\Enum\VatMode;
use App\Finance\Entity\Document;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\CompanyTaxProfileBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Finance\PLCategoryBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/**
 * Action'ы записи транзакции ДДС (этап 5.3 плана Cash; было CashTransactionService).
 * flush() перенесён из сервиса и матчера плановых платежей в Action'ы — тест
 * проверяет, что всё по-прежнему доходит до БД.
 */
final class CashTransactionActionsTest extends IntegrationTestCase
{
    private Company $company;
    private MoneyAccount $account;
    private CashflowCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $user = UserBuilder::aUser()->withEmail('cash-actions@example.com')->build();
        $this->company = CompanyBuilder::aCompany()->withOwner($user)->withName('Actions')->build();
        $this->account = new MoneyAccount(Uuid::uuid4()->toString(), $this->company, MoneyAccountType::BANK, 'Main', 'RUB');
        $this->account->setOpeningBalance('0');
        $this->account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $this->category = new CashflowCategory(Uuid::uuid4()->toString(), $this->company);
        $this->category->setName('Аренда');
        $this->category->setAllowPlDocument(true);
        $plCategory = PLCategoryBuilder::aPLCategory()->withId(Uuid::uuid4()->toString())->forCompany($this->company)->withName('Аренда')->build();
        $this->category->setPlCategory($plCategory);

        $project = new ProjectDirection(Uuid::uuid4()->toString(), $this->company, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter((string) $this->company->getId(), FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);

        foreach ([$user, $this->company, $this->account, $plCategory, $this->category, $project, $center] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $this->company->getId(), $project, $center));
        $this->em->flush();
    }

    /** @return iterable<array{string}> */
    public static function balanceChanges(): iterable
    {
        yield ['delete'];
        yield ['restore'];
        yield ['edit'];
    }

    #[DataProvider('balanceChanges')]
    public function testBalanceChangeRequiresOpenAccount(string $change): void
    {
        $tx = $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10'));
        if ('restore' === $change) {
            $this->action(DeleteCashTransactionAction::class)($tx, null, 'test');
        }
        $this->account->setIsActive(false);
        $this->em->flush();
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счёт закрыт');
        match ($change) {
            'delete' => $this->action(DeleteCashTransactionAction::class)($tx, null, 'test'),
            'restore' => $this->action(RestoreCashTransactionAction::class)($tx),
            default => $this->action(\App\Cash\Application\Transaction\UpdateCashTransactionAction::class)($tx, $this->dto('200.00', '2024-02-10')),
        };
    }

    public function testClosedAfterAccountWasLoaded(): void
    {
        $this->connection->executeStatement('UPDATE money_account SET is_active=false WHERE company_id=? AND id=?', [$this->company->getId(), $this->account->getId()]);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Счёт закрыт');
        $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10'));
    }

    /**
     * Две одновременные отправки формы: обе не нашли транзакцию по ключу, вторая упирается в PK
     * и возвращает транзакцию первой, а не 500.
     */
    public function testConcurrentSubmissionWithSameKeyReturnsFirstTransaction(): void
    {
        $key = Uuid::uuid7()->toString();
        $first = $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10', $key));
        self::assertSame($key, $first->getId());
        $this->em->clear();

        $action = $this->actionMissingTheKey();

        $second = $action($this->dto('100.00', '2024-02-10', $key));

        self::assertSame($key, $second->getId());
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM cash_transaction WHERE company_id = :company',
            ['company' => $this->company->getId()],
        ));
    }

    /** Гонка формы с отпечатком: те же данные — операция первой отправки, другие — отказ, а не молчаливая потеря правок. */
    #[DataProvider('concurrentEntries')]
    public function testConcurrentSubmissionByKeyComparesTheEntry(string $amount, bool $conflict): void
    {
        $key = Uuid::uuid7()->toString();
        $this->action(CreateCashTransactionByKeyAction::class)($this->dto('100.00', '2024-02-10', $key));
        $this->em->clear();
        $second = new CreateCashTransactionByKeyAction($this->actionMissingTheKey(), self::getContainer()->get(CashTransactionEntryFingerprint::class));

        try {
            $id = $second($this->dto($amount, '2024-02-10', $key))->getId();
            self::assertFalse($conflict, 'Другие данные с тем же ключом должны быть отклонены.');
            self::assertSame($key, $id);
        } catch (CashTransactionAlreadySavedException $exception) {
            self::assertTrue($conflict);
            self::assertSame(409, $exception->httpStatus());
        }
        self::assertSame(['100.00'], $this->connection->fetchFirstColumn('SELECT amount FROM cash_transaction WHERE company_id = :company', ['company' => $this->company->getId()]));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function concurrentEntries(): iterable
    {
        yield 'те же данные' => ['100', false];
        yield 'другая сумма' => ['250.00', true];
    }

    /**
     * Сбой после записи транзакции (здесь — в пересчёте остатков) откатывает и транзакцию:
     * повтор формы с тем же ключом создаёт её заново вместе с остатками, а не возвращает
     * «готовую» с непересчитанными остатками.
     */
    public function testFailureAfterFlushRollsBackAndRetryCreatesWithBalances(): void
    {
        $key = Uuid::uuid7()->toString();
        $container = self::getContainer();
        $registry = $container->get(ManagerRegistry::class);
        $failingRecalculator = new class($container->get(\App\Cash\Repository\Accounts\MoneyAccountRepository::class), $container->get(\App\Cash\Service\Accounts\AccountBalanceService::class)) extends \App\Cash\Application\Service\Accounts\DailyBalanceRecalculator {
            public function recalcRange(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, ?array $accountIds = null): void
            {
                throw new \RuntimeException('Пересчёт упал.');
            }
        };
        $failing = new AddCashTransactionAction(
            $this->em,
            $container->get(\App\Cash\Application\Service\CashSettlementSourceLifecycle::class),
            $container->get(\App\Cash\Application\Service\Transaction\CashTransactionService::class),
            $failingRecalculator,
            $container->get(CashTransactionRepository::class),
            $container->get(\App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher::class),
            $container->get('event_dispatcher'),
            $container->get(\App\Cash\Application\Service\CashTransactionResponsibilityCenterResolver::class),
            $container->get(\App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer::class),
            $registry,
        );

        try {
            $failing($this->dto('100.00', '2024-02-10', $key));
            self::fail('Ожидался сбой пересчёта.');
        } catch (\RuntimeException) {
        }

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE id = :id', ['id' => $key]));

        $registry->resetManager();
        $freshManager = $registry->getManager();
        self::assertInstanceOf(\Doctrine\ORM\EntityManagerInterface::class, $freshManager);
        $this->em = $freshManager;
        $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10', $key));

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM cash_transaction WHERE id = :id', ['id' => $key]));
        self::assertSame('100.00', (string) $this->connection->fetchOne(
            'SELECT outflow FROM money_account_daily_balance WHERE money_account_id = :account AND date = :date',
            ['account' => $this->account->getId(), 'date' => '2024-02-10'],
        ));
    }

    public function testKeyOfAnotherCompanyIsNotTreatedAsRepeat(): void
    {
        $key = Uuid::uuid7()->toString();
        $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10', $key));
        $this->em->clear();

        $user = UserBuilder::aUser()->withId(Uuid::uuid4()->toString())->withEmail('cash-actions-other@example.com')->build();
        $other = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->withOwner($user)->withName('Other')->build();
        $account = new MoneyAccount(Uuid::uuid4()->toString(), $other, MoneyAccountType::BANK, 'Other', 'RUB');
        $account->setOpeningBalanceDate(new \DateTimeImmutable('2024-01-01'));
        $project = new ProjectDirection(Uuid::uuid4()->toString(), $other, 'Общий', ProjectDirection::CODE_GENERAL);
        $center = new FinancialResponsibilityCenter((string) $other->getId(), FinancialResponsibilityCenter::CODE_GENERAL, FinancialResponsibilityCenter::NAME_GENERAL);
        foreach ([$user, $other, $account, $project, $center] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->persist(new FinancialResponsibilityCenterProject((string) $other->getId(), $project, $center));
        $this->em->flush();

        $dto = $this->dto('100.00', '2024-02-10', $key);
        $dto->companyId = (string) $other->getId();
        $dto->moneyAccountId = (string) $account->getId();
        $dto->cashflowCategoryId = null;

        $this->expectException(UniqueConstraintViolationException::class);
        $this->action(AddCashTransactionAction::class)($dto);
    }

    /**
     * НДС операции — по налоговому профилю компании на дату операции, а не по текущему режиму.
     */
    public function testAddTakesVatFromTaxProfileOnOperationDate(): void
    {
        $companyId = (string) $this->company->getId();
        $profile = CompanyTaxProfileBuilder::aProfile()->forCompany($companyId);
        $this->em->persist($profile->withId(Uuid::uuid7()->toString())->with(TaxRegime::USN, VatMode::EXEMPT)->build());
        $this->em->persist($profile->withId(Uuid::uuid7()->toString())->with(TaxRegime::USN, VatMode::USN_5)->validFrom('2024-03-01')->build());
        $this->em->flush();

        $february = $this->action(AddCashTransactionAction::class)($this->dto('105.00', '2024-02-10'));
        $march = $this->action(AddCashTransactionAction::class)($this->dto('105.00', '2024-03-05'));

        self::assertNull($february->getVatRatePercent());
        self::assertNull($february->getVatAmount());
        self::assertSame(5, $march->getVatRatePercent());
        self::assertSame('5.00', $march->getVatAmount());
    }

    public function testDraftPlanDoesNotPreventCashOperation(): void
    {
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $this->company, $this->category, new \DateTimeImmutable('2024-02-10'), '500.00');
        $this->em->persist($plan);
        $this->em->flush();

        $tx = $this->action(AddCashTransactionAction::class)($this->dto('500.00', '2024-02-10'));

        self::assertSame(PaymentPlanStatus::DRAFT, $plan->getStatus());
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM payment_plan_match WHERE plan_id = ?', [$plan->getId()]));
        self::assertSame('500.00', $this->connection->fetchOne('SELECT amount FROM cash_transaction WHERE id = ?', [$tx->getId()]));
    }

    public function testIncomingCashDoesNotPayOutgoingPlan(): void
    {
        $plan = new PaymentPlan(Uuid::uuid7()->toString(), $this->company, $this->category, new \DateTimeImmutable('2024-02-10'), '500.00');
        $plan->setStatus(PaymentPlanStatus::APPROVED);
        $this->em->persist($plan);
        $this->em->flush();

        $dto = $this->dto('500.00', '2024-02-10');
        $dto->direction = CashDirection::INFLOW;
        $dto->cashflowCategoryId = null;
        $this->action(AddCashTransactionAction::class)($dto);

        self::assertSame(PaymentPlanStatus::APPROVED, $plan->getStatus());
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM payment_plan_match WHERE plan_id = ?', [$plan->getId()]));
    }

    public function testFacadeRejectsNegativeAmountWithoutCategory(): void
    {
        $this->expectException(\DomainException::class);

        $this->action(\App\Cash\Facade\CashFacade::class)->createTransaction(new \App\Cash\Application\DTO\CreateCashTransactionCommand(
            (string) $this->company->getId(),
            (string) $this->account->getId(),
            CashDirection::OUTFLOW,
            '-25.00',
            'RUB',
            new \DateTimeImmutable('2024-02-10'),
        ));
    }

    public function testAddPersistsPaymentPlanMatch(): void
    {
        $plan = new PaymentPlan(Uuid::uuid4()->toString(), $this->company, $this->category, new \DateTimeImmutable('2024-02-10'), '500.00');
        $plan->setStatus(PaymentPlanStatus::APPROVED);
        $this->em->persist($plan);
        $this->em->flush();

        $tx = $this->action(AddCashTransactionAction::class)($this->dto('500.00', '2024-02-10'));
        $txId = (string) $tx->getId();
        $planId = (string) $plan->getId();
        $this->em->clear();

        $match = $this->em->getRepository(PaymentPlanMatch::class)->findOneBy(['transaction' => $txId]);
        self::assertInstanceOf(PaymentPlanMatch::class, $match);
        self::assertSame($planId, $match->getPlan()->getId());
        $planFromDb = $this->em->find(PaymentPlan::class, $planId);
        self::assertSame(PaymentPlanStatus::PAID, $planFromDb?->getStatus());
    }

    public function testDeleteAndRestoreReachDatabase(): void
    {
        $cacheInvalidator = self::getContainer()->get(SnapshotCacheInvalidator::class);
        $versionBefore = $cacheInvalidator->resolveVersionForCompany($this->company);

        $tx = $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10'));
        $txId = (string) $tx->getId();
        // CashTransactionsChanged доходит до подписчика Analytics: версия кэша дашборда растёт.
        self::assertSame($versionBefore + 1, $cacheInvalidator->resolveVersionForCompany($this->company));

        $this->action(DeleteCashTransactionAction::class)($tx, null, 'test');
        self::assertSame($versionBefore + 2, $cacheInvalidator->resolveVersionForCompany($this->company));
        $this->em->clear();
        $deleted = $this->em->find(CashTransaction::class, $txId);
        self::assertInstanceOf(CashTransaction::class, $deleted);
        self::assertTrue($deleted->isDeleted());

        $this->action(RestoreCashTransactionAction::class)($deleted);
        $this->em->clear();
        self::assertFalse($this->em->find(CashTransaction::class, $txId)?->isDeleted());
    }

    public function testDeleteRechecksPeriodAfterCompanyWasLoaded(): void
    {
        $tx = $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10'));
        $this->connection->executeStatement(
            'UPDATE companies SET finance_lock_before = :date WHERE id = :id',
            ['date' => '2024-03-01', 'id' => $this->company->getId()],
        );

        try {
            $this->action(DeleteCashTransactionAction::class)($tx);
            self::fail('FinancePeriodLockedException expected.');
        } catch (FinancePeriodLockedException) {
        }

        self::assertNull($this->connection->fetchOne('SELECT deleted_at FROM cash_transaction WHERE id = ?', [$tx->getId()]));
    }

    public function testDeleteInLockedPeriodWritesNothing(): void
    {
        $tx = $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10'));
        $this->company->setFinanceLockBefore(new \DateTimeImmutable('2024-03-01'));
        $this->em->flush();

        try {
            $this->action(DeleteCashTransactionAction::class)($tx);
            self::fail('FinancePeriodLockedException expected.');
        } catch (FinancePeriodLockedException) {
        }

        $this->em->clear();
        self::assertFalse($this->em->find(CashTransaction::class, (string) $tx->getId())?->isDeleted());
    }

    public function testPnlDocumentForFullyAllocatedTransactionIsRejected(): void
    {
        $tx = $this->action(AddCashTransactionAction::class)($this->dto('100.00', '2024-02-10'));
        $documentId = (string) $this->action(CreateDocumentFromTransactionAction::class)($tx, false)->documentId;
        $this->em->clear();
        self::assertInstanceOf(Document::class, $this->em->find(Document::class, $documentId));

        $tx = $this->em->find(CashTransaction::class, (string) $tx->getId());
        self::assertInstanceOf(CashTransaction::class, $tx);

        $this->expectException(\App\Cash\Exception\CashDocumentOperationException::class);

        $this->action(CreateDocumentFromTransactionAction::class)($tx, false);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function action(string $class): object
    {
        $action = self::getContainer()->get($class);
        self::assertInstanceOf($class, $action);

        return $action;
    }

    private function dto(string $amount, string $date, ?string $idempotencyKey = null): CashTransactionDTO
    {
        $dto = new CashTransactionDTO();
        $dto->idempotencyKey = $idempotencyKey;
        $dto->companyId = (string) $this->company->getId();
        $dto->moneyAccountId = (string) $this->account->getId();
        $dto->direction = CashDirection::OUTFLOW;
        $dto->amount = $amount;
        $dto->currency = 'RUB';
        $dto->occurredAt = new \DateTimeImmutable($date);
        $dto->cashflowCategoryId = $this->category->getId();

        return $dto;
    }

    /** AddCashTransactionAction, чей поиск по ключу «не успел» увидеть первую отправку. */
    private function actionMissingTheKey(): AddCashTransactionAction
    {
        $registry = self::getContainer()->get(ManagerRegistry::class);
        // Поиск по ключу «не успел» увидеть транзакцию первой отправки.
        $missingLookup = new class($registry) extends CashTransactionRepository {
            public function findOneByIdAndCompanyId(string $id, string $companyId): ?CashTransaction
            {
                return null;
            }
        };
        $container = self::getContainer();

        return new AddCashTransactionAction(
            $this->em,
            $container->get(\App\Cash\Application\Service\CashSettlementSourceLifecycle::class),
            $container->get(\App\Cash\Application\Service\Transaction\CashTransactionService::class),
            $container->get(\App\Cash\Application\Service\Accounts\DailyBalanceRecalculator::class),
            $missingLookup,
            $container->get(\App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher::class),
            $container->get('event_dispatcher'),
            $container->get(\App\Cash\Application\Service\CashTransactionResponsibilityCenterResolver::class),
            $container->get(\App\Cash\Application\Service\Transaction\CashTransactionSplitSynchronizer::class),
            $registry,
        );
    }
}
