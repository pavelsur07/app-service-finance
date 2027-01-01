<?php

declare(strict_types=1);

namespace App\Balance\EventListener;

use App\Balance\Message\PostAccrualMessage;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsEventListener]
final class DispatchAccrualPostings
{
    private int $nextCheck = 0;

    public function __construct(private readonly Connection $db, private readonly MessageBusInterface $bus, private readonly LoggerInterface $logger)
    {
    }

    public function __invoke(WorkerRunningEvent $event): void
    {
        if (time() < $this->nextCheck || !in_array('async_pipeline', $event->getWorker()->getMetadata()->getTransportNames(), true) || $this->db->isTransactionActive()) {
            return;
        }
        $this->nextCheck = time() + 10;
        try {
            // Аренда, как у ДДС: истекает и при сбое между фиксацией SQL и отправкой сообщения.
            $jobs = $this->db->fetchAllAssociative(<<<'SQL'
                WITH batch AS (
                    SELECT s.company_id,s.source_id,s.due FROM balance_accrual_sources s
                    JOIN balance_books b ON b.company_id=s.company_id
                    WHERE s.due<=CURRENT_TIMESTAMP AND b.cash_settings->>'owner' IS NOT NULL AND b.cash_settings->>'accrualFrom' IS NOT NULL
                    ORDER BY s.due,s.company_id,s.source_id LIMIT 50 FOR UPDATE OF s SKIP LOCKED
                )
                UPDATE balance_accrual_sources s SET due=CURRENT_TIMESTAMP + INTERVAL '5 minutes'
                FROM batch WHERE s.company_id=batch.company_id AND s.source_id=batch.source_id
                RETURNING s.company_id,s.source_id
                SQL);
            foreach ($jobs as $job) {
                $this->bus->dispatch(new PostAccrualMessage($job['company_id'], $job['source_id']));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Не удалось передать начисления ОПиУ в очередь баланса.', ['error_class' => $e::class]);
        }
    }
}
