<?php

declare(strict_types=1);

namespace App\Balance\EventListener;

use App\Balance\Message\PostCashMessage;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsEventListener]
final class DispatchCashPostings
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
            // Аренда истекает и при сбое между фиксацией SQL и отправкой сообщения.
            $jobs = $this->db->fetchAllAssociative(<<<'SQL'
                WITH batch AS (
                    SELECT s.company_id,s.source_id,s.due,t.occurred_at,t.direction FROM balance_cash_sources s
                    JOIN balance_books b ON b.company_id=s.company_id
                    LEFT JOIN cash_transfer tr ON tr.company_id=s.company_id AND tr.id=s.source_id
                    LEFT JOIN cash_transaction t ON t.company_id=s.company_id AND t.id=COALESCE(tr.source_transaction_id,s.source_id)
                    WHERE s.due<=CURRENT_TIMESTAMP AND b.cash_settings->>'owner' IS NOT NULL
                    ORDER BY s.company_id,t.occurred_at NULLS FIRST,t.direction,s.due,s.source_id LIMIT 50 FOR UPDATE OF s SKIP LOCKED
                ), leased AS (
                    UPDATE balance_cash_sources s SET due=CURRENT_TIMESTAMP + INTERVAL '5 minutes'
                    FROM batch WHERE s.company_id=batch.company_id AND s.source_id=batch.source_id
                    RETURNING s.company_id,s.source_id
                )
                SELECT l.company_id,l.source_id FROM leased l JOIN batch USING(company_id,source_id)
                ORDER BY l.company_id,batch.occurred_at NULLS FIRST,batch.direction,batch.due,l.source_id
                SQL);
            foreach ($jobs as $job) {
                $this->bus->dispatch(new PostCashMessage($job['company_id'], $job['source_id']));
            }
        } catch (\Throwable $e) {
            $this->logger->error('Не удалось передать задания ДДС в очередь баланса.', ['error_class' => $e::class]);
        }
    }
}
