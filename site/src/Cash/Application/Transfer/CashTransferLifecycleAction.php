<?php

declare(strict_types=1);

namespace App\Cash\Application\Transfer;

use App\Cash\Application\Service\Accounts\DailyBalanceRecalculator;
use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\Transfer\CashTransferGuard;
use App\Cash\Domain\Event\CashTransactionsChanged;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Entity\Company;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class CashTransferLifecycleAction
{
    public function __construct(
        private CashTransferRepository $transferRepository,
        private AutoRuleDispatchGuard $autoRuleDispatchGuard,
        private CashTransferGuard $guard,
        private DailyBalanceRecalculator $recalculator,
        private EventDispatcherInterface $eventDispatcher,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function delete(
        string $companyId,
        string $transferId,
        ?string $actorUserId = null,
        ?string $reason = null,
    ): void {
        $this->changeDeletionState($companyId, $transferId, true, $actorUserId, $reason);
    }

    public function restore(string $companyId, string $transferId, ?string $actorUserId = null): void
    {
        $this->changeDeletionState($companyId, $transferId, false, $actorUserId);
    }

    private function changeDeletionState(
        string $companyId,
        string $transferId,
        bool $delete,
        ?string $actorUserId,
        ?string $reason = null,
    ): void {
        if (!Uuid::isValid($companyId) || !Uuid::isValid($transferId)) {
            throw new \DomainException('Перевод не найден.');
        }

        $preflightTransfer = $this->transferRepository->findOneByIdAndCompanyId($transferId, $companyId)
            ?? throw new \DomainException('Перевод не найден.');
        $this->assertConsistentState($preflightTransfer, $delete);
        $this->guard->assertPeriodIsOpen(
            $preflightTransfer->getCompany(),
            $preflightTransfer->getSourceTransaction()->getOccurredAt(),
        );

        $company = $this->autoRuleDispatchGuard->suppress(
            fn (): Company => $this->entityManager->wrapInTransaction(
                function () use ($companyId, $transferId, $delete, $actorUserId, $reason, $preflightTransfer): Company {
                    $this->entityManager->refresh($preflightTransfer->getCompany(), LockMode::PESSIMISTIC_READ);
                    $transfer = $this->transferRepository->findOneByIdAndCompanyIdForUpdate($transferId, $companyId)
                        ?? throw new \DomainException('Перевод не найден.');
                    // Preflight уже загрузил агрегат, а FOR UPDATE не перезаписывает
                    // управляемые сущности: перечитываем пару под блокировкой, иначе
                    // параллельная правка (смена счёта или даты) ушла бы мимо пересчёта.
                    $this->entityManager->refresh($transfer);
                    $this->entityManager->refresh($transfer->getSourceTransaction());
                    $this->entityManager->refresh($transfer->getTargetTransaction());
                    $this->assertConsistentState($transfer, $delete);

                    $company = $transfer->getCompany();
                    $this->recalculator->lockActiveAccounts($company, $transfer->getSourceTransaction()->getMoneyAccount(), $transfer->getTargetTransaction()->getMoneyAccount());
                    $this->guard->assertPeriodIsOpen($company, $transfer->getSourceTransaction()->getOccurredAt());

                    if ($delete) {
                        $transfer->markDeleted($actorUserId, $reason);
                        $transfer->getSourceTransaction()->markDeleted($actorUserId, $reason);
                        $transfer->getTargetTransaction()->markDeleted($actorUserId, $reason);
                    } else {
                        $transfer->restore();
                        $transfer->getSourceTransaction()->restore();
                        $transfer->getTargetTransaction()->restore();
                    }

                    $this->entityManager->persist(new AuditLog(
                        $companyId,
                        CashTransfer::class,
                        $transfer->getId(),
                        $delete ? AuditLogAction::SOFT_DELETE : AuditLogAction::RESTORE,
                        null,
                        $actorUserId,
                    ));
                    foreach ([$transfer->getSourceTransaction(), $transfer->getTargetTransaction()] as $transaction) {
                        $this->entityManager->persist(new AuditLog(
                            $companyId,
                            CashTransaction::class,
                            (string) $transaction->getId(),
                            $delete ? AuditLogAction::SOFT_DELETE : AuditLogAction::RESTORE,
                            null,
                            $actorUserId,
                        ));
                    }
                    $this->entityManager->flush();

                    $accountIds = [
                        (string) $transfer->getSourceTransaction()->getMoneyAccount()->getId(),
                        (string) $transfer->getTargetTransaction()->getMoneyAccount()->getId(),
                    ];
                    sort($accountIds, \SORT_STRING);
                    foreach ($accountIds as $accountId) {
                        $this->recalculator->recalcRange(
                            $company,
                            $transfer->getSourceTransaction()->getOccurredAt()->setTime(0, 0),
                            (new \DateTimeImmutable('today'))->setTime(0, 0),
                            [$accountId],
                        );
                    }

                    return $company;
                },
            ),
        );

        $this->eventDispatcher->dispatch(new CashTransactionsChanged((string) $company->getId()));
    }

    private function assertConsistentState(CashTransfer $transfer, bool $delete): void
    {
        $sourceDeleted = $transfer->getSourceTransaction()->isDeleted();
        $targetDeleted = $transfer->getTargetTransaction()->isDeleted();

        if ($delete && $transfer->isDeleted()) {
            throw new \DomainException('Перевод уже удалён.');
        }
        if (!$delete && !$transfer->isDeleted()) {
            throw new \DomainException('Перевод не удалён.');
        }
        if ($delete && ($sourceDeleted || $targetDeleted)) {
            throw new \DomainException('Состояние ног перевода нарушено; удаление остановлено.');
        }
        if (!$delete && (!$sourceDeleted || !$targetDeleted)) {
            throw new \DomainException('Состояние ног перевода нарушено; восстановление остановлено.');
        }
    }
}
