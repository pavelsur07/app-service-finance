<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Application;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanService;
use App\Cash\Application\Transaction\BulkDeleteCashTransactionsAction;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Exception\FinancePeriodLockedException;
use App\Cash\Repository\PaymentPlan\PaymentPlanMatchRepository;
use App\Cash\Repository\PaymentPlan\PaymentPlanRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Shared\Audit\AuditContextProvider;
use App\Tests\Builders\Cash\MoneyAccountBuilder;
use App\Tests\Builders\Company\CompanyBuilder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class BulkDeleteCashTransactionsActionTest extends TestCase
{
    /** @var list<CashTransactionsChanged> */
    private array $dispatched = [];

    /**
     * @param mixed[] $selection
     */
    #[DataProvider('invalidSelections')]
    public function testRejectsInvalidSelectionBeforeRepositoryLookup(array $selection): void
    {
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->build();
        $repository = $this->createMock(CashTransactionRepository::class);
        $repository->expects(self::never())->method('findActiveByIdsAndCompanyId');
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('persist');
        $entityManager->expects(self::never())->method('flush');
        $recalculator = $this->createMock(DailyBalanceRecalculator::class);
        $recalculator->expects(self::never())->method('recalcRange');

        $action = new BulkDeleteCashTransactionsAction(
            $repository,
            $entityManager,
            $this->lifecycle($entityManager, $repository),
            $recalculator,
            $this->dispatcher(),
            $this->matcher(),
        );

        $this->expectException(\DomainException::class);
        $action($company, $selection, null);
    }

    /**
     * @return iterable<string, array{mixed[]}>
     */
    public static function invalidSelections(): iterable
    {
        yield 'empty' => [[]];
        yield 'invalid UUID' => [['not-a-uuid']];
        yield 'more than one batch' => [array_map(
            static fn (): string => Uuid::uuid4()->toString(),
            range(1, 101),
        )];
    }

    public function testDeletesSelectionWithOneBatchAndOneRecalculation(): void
    {
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->build();
        $firstAccount = $this->account($company);
        $secondAccount = $this->account($company);
        $first = $this->transaction($company, $firstAccount, '2026-08-05');
        $second = $this->transaction($company, $secondAccount, '2026-08-07');
        $ids = [$first->getId(), $second->getId()];

        $repository = $this->createMock(CashTransactionRepository::class);
        $repository->expects(self::once())
            ->method('findActiveByIdsAndCompanyId')
            ->with($ids, $company->getId())
            ->willReturn([$first, $second]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(2))->method('persist');
        $entityManager->expects(self::once())->method('flush');

        $recalculator = $this->createMock(DailyBalanceRecalculator::class);
        $recalculator->expects(self::once())
            ->method('recalcRange')
            ->with(
                $company,
                new \DateTimeImmutable('2026-08-05'),
                new \DateTimeImmutable('today'),
                self::callback(static function (array $accountIds) use ($firstAccount, $secondAccount): bool {
                    sort($accountIds);
                    $expected = [$firstAccount->getId(), $secondAccount->getId()];
                    sort($expected);

                    return $expected === $accountIds;
                }),
            );

        $repository->expects(self::atLeastOnce())
            ->method('hasAnyTransferAggregateByIdsAndCompanyId')
            ->with($ids, $company->getId())
            ->willReturn(false);

        $deletedCount = (new BulkDeleteCashTransactionsAction(
            $repository,
            $entityManager,
            $this->lifecycle($entityManager, $repository),
            $recalculator,
            $this->dispatcher(),
            $this->matcher($company, $ids),
        ))($company, $ids, '22222222-2222-2222-2222-222222222222');

        self::assertSame(2, $deletedCount);
        self::assertEquals([new CashTransactionsChanged((string) $company->getId())], $this->dispatched);
        self::assertTrue($first->isDeleted());
        self::assertTrue($second->isDeleted());
    }

    public function testDeletionCommittedBeforeLockCannotBeUndoneBySecondUser(): void
    {
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->build();
        $row = $this->transaction($company, $this->account($company), '2026-08-05');
        $repository = $this->createMock(CashTransactionRepository::class);
        $repository->method('findActiveByIdsAndCompanyId')->willReturn([$row]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('refresh')->willReturnCallback(static function (object $entity) use ($row): void {
            if ($entity === $row) {
                $row->markDeleted(null);
            }
        });
        $em->expects(self::never())->method('persist');
        $action = new BulkDeleteCashTransactionsAction($repository, $em, $this->lifecycle($em, $repository), $this->createMock(DailyBalanceRecalculator::class), $this->dispatcher(), $this->matcher());
        $this->expectException(\DomainException::class);
        $action($company, [$row->getId()], null);
    }

    public function testLockedTransactionRejectsWholeSelectionBeforeMutation(): void
    {
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->build();
        $company->setFinanceLockBefore(new \DateTimeImmutable('2026-08-06'));
        $account = $this->account($company);
        $locked = $this->transaction($company, $account, '2026-08-05');
        $open = $this->transaction($company, $account, '2026-08-06');

        $repository = $this->createMock(CashTransactionRepository::class);
        $repository->method('findActiveByIdsAndCompanyId')->willReturn([$locked, $open]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $recalculator = $this->createMock(DailyBalanceRecalculator::class);
        $recalculator->expects(self::never())->method('recalcRange');

        $action = new BulkDeleteCashTransactionsAction(
            $repository,
            $entityManager,
            $this->lifecycle($entityManager, $repository),
            $recalculator,
            $this->dispatcher(),
            $this->matcher(),
        );

        try {
            $action($company, [$locked->getId(), $open->getId()], null);
            self::fail('Закрытый период должен отклонять всю массовую операцию.');
        } catch (FinancePeriodLockedException) {
            self::assertFalse($locked->isDeleted());
            self::assertFalse($open->isDeleted());
            self::assertSame([], $this->dispatched);
        }
    }

    public function testRejectsSelectionContainingTransferLegBeforeMutation(): void
    {
        $company = CompanyBuilder::aCompany()->withId(Uuid::uuid4()->toString())->build();
        $transaction = $this->transaction($company, $this->account($company), '2026-08-07');
        $ids = [$transaction->getId()];
        $repository = $this->createMock(CashTransactionRepository::class);
        $repository->method('findActiveByIdsAndCompanyId')->willReturn([$transaction]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $recalculator = $this->createMock(DailyBalanceRecalculator::class);
        $recalculator->expects(self::never())->method('recalcRange');
        $repository->method('hasAnyTransferAggregateByIdsAndCompanyId')->willReturn(true);

        $action = new BulkDeleteCashTransactionsAction(
            $repository,
            $entityManager,
            $this->lifecycle($entityManager, $repository),
            $recalculator,
            $this->dispatcher(),
            $this->matcher(),
        );

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Операции перевода нельзя удалить отдельно.');

        $action($company, $ids, null);
    }

    /**
     * Матчер на заглушках: связей с планами у операций нет. С `$expectedIds` проверяет, что
     * связи ищутся ровно у удаляемых операций этой компании.
     *
     * @param list<string|null>|null $expectedIds
     */
    private function matcher(?Company $company = null, ?array $expectedIds = null): PaymentPlanMatcher
    {
        $matches = $this->createMock(PaymentPlanMatchRepository::class);
        if (null !== $expectedIds && null !== $company) {
            sort($expectedIds);
            $matches->expects(self::once())
                ->method('findByTransactionIdsAndCompanyId')
                ->with(self::callback(static function (array $ids) use ($expectedIds): bool {
                    sort($ids);

                    return $expectedIds === $ids;
                }), $company->getId())
                ->willReturn([]);
        } else {
            $matches->method('findByTransactionIdsAndCompanyId')->willReturn([]);
        }

        return new PaymentPlanMatcher(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(PaymentPlanRepository::class),
            $matches,
            new PaymentPlanService(),
            $this->createStub(AuditContextProvider::class),
        );
    }

    private function dispatcher(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(CashTransactionsChanged::class, function (CashTransactionsChanged $event): void {
            $this->dispatched[] = $event;
        });

        return $dispatcher;
    }

    private function account(Company $company): MoneyAccount
    {
        return MoneyAccountBuilder::aMoneyAccount()
            ->withId(Uuid::uuid4()->toString())
            ->forCompany($company)
            ->build();
    }

    private function transaction(
        Company $company,
        MoneyAccount $account,
        string $occurredAt,
    ): CashTransaction {
        return new CashTransaction(
            Uuid::uuid4()->toString(),
            $company,
            $account,
            CashDirection::OUTFLOW,
            '100.00',
            'RUB',
            new \DateTimeImmutable($occurredAt),
        );
    }

    /**
     * @param EntityManagerInterface&\PHPUnit\Framework\MockObject\MockObject $entityManager
     * @param CashTransactionRepository&\PHPUnit\Framework\MockObject\MockObject $repository
     */
    private function lifecycle(EntityManagerInterface $entityManager, CashTransactionRepository $repository): \App\Cash\Application\Service\CashSettlementSourceLifecycle
    {
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn (callable $callback): mixed => $callback());
        $repository->method('getSettlementSourceForUpdate')->willReturn(new \App\Cash\Application\DTO\CashSettlementSource(Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), null, \App\Shared\Domain\ValueObject\Money::fromString('1.00', 'RUB'), new \DateTimeImmutable('2026-11-01'), CashDirection::OUTFLOW, false, false, 'test'));

        return new \App\Cash\Application\Service\CashSettlementSourceLifecycle($entityManager, $repository, $this->dispatcher());
    }
}
