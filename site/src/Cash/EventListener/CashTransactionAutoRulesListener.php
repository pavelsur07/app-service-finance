<?php

declare(strict_types=1);

namespace App\Cash\EventListener;

use App\Cash\Application\Service\AutoRule\AutoRuleDispatchGuard;
use App\Cash\Application\Service\AutoRule\DebouncedRangeEnqueuer;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
final class CashTransactionAutoRulesListener
{
    private const MATCH_INPUT_FIELDS = [
        'moneyAccount',
        'counterparty',
        'direction',
        'amount',
        'occurredAt',
        'description',
        'currency',
        'importSource',
        'docType',
        'cardPayment',
        'isTransfer',
    ];

    private ?string $producerTransactionId = null;

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly DebouncedRangeEnqueuer $debouncer,
        private readonly AutoRuleDispatchGuard $dispatchGuard,
        #[Autowire(service: 'monolog.logger.autorules')]
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function onFlush(): void
    {
        $this->producerTransactionId = null;
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof CashTransaction || $this->dispatchGuard->isSuppressed()) {
            return;
        }

        $changeSet = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);
        if ([] === array_intersect(self::MATCH_INPUT_FIELDS, array_keys($changeSet))) {
            return;
        }

        $this->enqueue($entity, $args->getObjectManager()->getConnection());
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if (!$entity instanceof CashTransaction || $this->dispatchGuard->isSuppressed()) {
            return;
        }

        $this->enqueue($entity, $args->getObjectManager()->getConnection());
    }

    private function enqueue(CashTransaction $entity, Connection $connection): void
    {
        // Doctrine calls postPersist and postUpdate inside the database transaction.
        $producerTransactionId = $connection->isTransactionActive()
            ? $this->producerTransactionId ??= (string) $connection->fetchOne('SELECT pg_current_xact_id()::text')
            : null;
        $companyId = (string) $entity->getCompany()->getId();
        $moneyAccountId = (string) $entity->getMoneyAccount()->getId();
        $occurredAt = $entity->getOccurredAt();
        $dayStart = $occurredAt->setTime(0, 0, 0);
        $dayEnd = $occurredAt->setTime(23, 59, 59);
        $correlationId = Uuid::uuid7()->toString();

        if ($this->debouncer->shouldEnqueueCompanyDay($companyId, $dayStart, $moneyAccountId)) {
            $accountIds = [$moneyAccountId];
            $this->bus->dispatch(
                new EnqueueAutoRulesForRange(
                    $companyId, $dayStart, $dayEnd, $accountIds, $correlationId,
                    producerTransactionId: $producerTransactionId,
                ),
                [new DelayStamp(10000)]
            );
            $this->logger?->info('[AutoRules] enqueued', [
                'companyId' => $companyId,
                'correlationId' => $correlationId,
                'day' => $dayStart->format('Y-m-d'),
                'moneyAccountIds' => $accountIds,
            ]);
        } else {
            $this->bus->dispatch(
                new ApplyAutoRulesForTransaction(
                    (string) $entity->getId(), $companyId, new \DateTimeImmutable(), $correlationId,
                    producerTransactionId: $producerTransactionId,
                ),
                [new DelayStamp(10000)]
            );
            $this->logger?->debug('[AutoRules] enqueued_transaction_fallback', [
                'companyId' => $companyId,
                'correlationId' => $correlationId,
                'day' => $dayStart->format('Y-m-d'),
                'moneyAccountId' => $moneyAccountId,
                'transactionId' => $entity->getId(),
            ]);
        }
    }
}
