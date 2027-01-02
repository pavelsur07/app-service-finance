<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\CashSettlementSourceLifecycle;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class RestoreCashTransactionsAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private CashTransactionRepository $repository,
        private CashSettlementSourceLifecycle $lifecycle,
        private RestoreCashTransactionAction $restore,
        private EventDispatcherInterface $events,
        private DailyBalanceRecalculator $balances,
        private AutoRuleDispatchGuard $guard,
        private AuditContextProvider $audit,
        private PaymentPlanMatcher $paymentPlanMatcher,
    ) {
    }

    /** @param list<string> $ids */
    public function __invoke(Company $company, array $ids): int
    {
        $companyId = (string) $company->getId();
        $this->em->wrapInTransaction(function () use ($ids, $company, $companyId): void {
            $this->lifecycle->lockCompany($company);
            $ids = array_map('strtolower', $ids);
            if (count(array_unique($ids)) !== count($ids)) {
                throw new \DomainException('Проверьте список операций — есть повторяющиеся идентификаторы.');
            }
            sort($ids);
            $rows = [];
            foreach ($ids as $id) {
                $tx = $this->repository->findOneByIdAndCompanyId($id, $companyId) ?? throw new \DomainException('Операция недоступна.');
                $this->lifecycle->lock($tx);
                if (!$tx->isDeleted()) {
                    throw new \DomainException('Операция уже восстановлена.');
                }
                $rows[$tx->getId()] = $tx;
            }
            $this->balances->lockActiveAccounts($company, ...array_values(array_map(static fn ($tx) => $tx->getMoneyAccount(), $rows)));
            $from = [];
            foreach ($rows as $tx) {
                $this->restore->restoreLocked($tx);
                $this->em->persist(new AuditLog($companyId, CashTransaction::class, (string) $tx->getId(), AuditLogAction::RESTORE, null, $this->audit->getActorUserId()));
                $account = (string) $tx->getMoneyAccount()->getId();
                $from[$account] = min($from[$account] ?? $tx->getOccurredAt(), $tx->getOccurredAt());
            }
            $this->guard->suppress(fn () => $this->em->flush());
            ksort($from);
            foreach ($from as $account => $date) {
                $this->balances->recalcRange($company, $date->setTime(0, 0), new \DateTimeImmutable('today'), [$account]);
            }

            // Удаление сняло связи с планами — восстановленные операции сопоставляются заново.
            // Планы пакета блокируются в порядке операций, а не UUID плана: занятый другой
            // транзакцией кандидат пропускается без ожидания, иначе возможен дедлок с календарём.
            // flush() после каждой связи: занятость плана следующая операция читает из БД.
            foreach ($rows as $tx) {
                if (null !== $this->paymentPlanMatcher->matchForTransaction($tx, skipLockedPlans: true)) {
                    $this->guard->suppress(fn () => $this->em->flush());
                }
            }
        });
        $this->events->dispatch(new CashTransactionsChanged($companyId));

        return count($ids);
    }
}
