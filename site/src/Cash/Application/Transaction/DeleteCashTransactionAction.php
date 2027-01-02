<?php

declare(strict_types=1);

namespace App\Cash\Application\Transaction;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\PaymentPlan\PaymentPlanMatcher;
use App\Cash\Application\Service\Transaction\CashTransactionService;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class DeleteCashTransactionAction
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly \App\Cash\Application\Service\CashSettlementSourceLifecycle $settlementLifecycle,
        private readonly CashTransactionService $transactions,
        private readonly DailyBalanceRecalculator $recalculator,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly PaymentPlanMatcher $paymentPlanMatcher,
    ) {
    }

    /**
     * Удаление транзакции.
     * Сначала удаляем и фиксируем это в БД, затем запускаем пересчёт по затронутому счёту.
     */
    public function __invoke(CashTransaction $tx, ?string $userId = null, ?string $reason = null): void
    {
        $this->transactions->assertStandaloneTransaction($tx);

        $this->entityManager->wrapInTransaction(function () use ($tx, $userId, $reason): void {
            $this->settlementLifecycle->lockCompany($tx->getCompany());
            $this->settlementLifecycle->lock($tx);
            $this->settlementLifecycle->changing($tx, true);

            $this->transactions->assertStandaloneTransaction($tx);

            $company = $tx->getCompany();

            // --- Безопасность: нельзя удалять транзакцию из закрытого периода
            $this->transactions->assertNotLockedForCompany($company, $tx->getOccurredAt());

            $account = $tx->getMoneyAccount();
            $this->recalculator->lockActiveAccounts($company, $account);

            // Диапазон пересчёта
            $from = $tx->getOccurredAt()->setTime(0, 0);
            $to = (new \DateTimeImmutable('today'))->setTime(0, 0);

            // Как в пакетном удалении, журнал нужно записать до flush, пока Doctrine ещё планирует INSERT.
            $this->entityManager->persist(new AuditLog(
                (string) $company->getId(),
                CashTransaction::class,
                (string) $tx->getId(),
                AuditLogAction::SOFT_DELETE,
                null,
                $userId,
            ));
            $tx->markDeleted($userId, $reason);
            $this->entityManager->flush(); // ← flush перед пересчётом обязателен

            // Для удаления действуем так же: сначала фиксируем изменение, потом обновляем факты,
            // и только после этого повышаем версию snapshot cache. Такой порядок гарантирует,
            // что новый cache key укажет на уже актуальное состояние регистров и остатков.
            // Пересчёт по счёту
            $this->recalculator->recalcRange($company, $from, $to, [(string) $account->getId()]);

            // Оплата плана держалась на этой операции: связь снимается, план снова ждёт оплату.
            // План блокируется последним — порядок как при создании и правке операции.
            if ($this->paymentPlanMatcher->releaseForTransactions((string) $company->getId(), [$tx]) > 0) {
                $this->entityManager->flush();
            }
        });
        $this->eventDispatcher->dispatch(new CashTransactionsChanged((string) $tx->getCompany()->getId()));
    }
}
