<?php

declare(strict_types=1);

namespace App\Cash\EventListener;

use App\Cash\Entity\PaymentPlan\PaymentPlan;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transaction\CashTransactionSplit;
use App\Cash\Enum\PaymentPlan\PaymentPlanStatus;
use App\Cash\Message\ReconcilePaymentPlansMessage;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class PaymentReconciliationListener
{
    /** @var array<string, array<string, array<string,true>>> */
    private array $changes = [];

    public function __construct(private readonly MessageBusInterface $bus, private readonly LoggerInterface $logger)
    {
    }

    public function onFlush(OnFlushEventArgs $event): void
    {
        $this->changes = [];
        $unit = $event->getObjectManager()->getUnitOfWork();
        foreach (array_merge($unit->getScheduledEntityInsertions(), $unit->getScheduledEntityUpdates()) as $entity) {
            if ($entity instanceof PaymentPlan) {
                if (!\in_array($entity->getStatus(), [PaymentPlanStatus::PLANNED, PaymentPlanStatus::APPROVED], true)
                    || null === $entity->getPlannedAt()
                    || [] === array_intersect(['plannedAt', 'amount', 'moneyAccount', 'currency', 'type', 'counterparty', 'cashflowCategory', 'status'], array_keys($unit->getEntityChangeSet($entity)))) {
                    continue;
                }
                $day = $entity->getPlannedAt();
            } else {
                // У банковского импорта строка со статьёй часто появляется только после авторегламента.
                if ($entity instanceof CashTransaction && !$unit->isScheduledForInsert($entity)
                    && [] === array_intersect(['cashflowCategory', 'counterparty'], array_keys($unit->getEntityChangeSet($entity)))) {
                    continue;
                }
                if ($entity instanceof CashTransactionSplit) {
                    $entity = $entity->getCashTransaction();
                }
                if (!$entity instanceof CashTransaction || $entity->isTransfer() || $entity->isDeleted()
                    || (null === $entity->getImportSource() && null === $entity->getExternalId())
                    || null === $entity->getCounterparty()) {
                    continue;
                }
                $day = $entity->getOccurredAt();
            }
            $this->changes[(string) $entity->getCompany()->getId()][$day->format('Y-m-d')][(string) $entity->getId()] = true;
        }
    }

    public function postFlush(PostFlushEventArgs $event): void
    {
        if ([] === $this->changes) {
            return;
        }
        $changes = $this->changes;
        $this->changes = [];
        $db = $event->getObjectManager()->getConnection();
        $xid = $db->isTransactionActive() ? (string) $db->fetchOne('SELECT pg_current_xact_id()::text') : null;
        foreach ($changes as $company => $days) {
            foreach ($days as $date => $ids) {
                $day = new \DateTimeImmutable($date);
                try {
                    $this->bus->dispatch(new ReconcilePaymentPlansMessage(
                        $company, $day->modify('-1 day')->format('Y-m-d'), $day->modify('+1 day')->format('Y-m-d'),
                        array_keys($ids), $xid,
                    ), [new DelayStamp(10000)]);
                } catch (\Symfony\Component\Messenger\Exception\TransportException $error) {
                    // После commit исходную запись повторять нельзя. Остаются ночная и ручная сверки.
                    $this->logger->error('Could not enqueue cash reconciliation', ['companyId' => $company, 'day' => $date, 'error' => $error::class]);
                }
            }
        }
    }
}
