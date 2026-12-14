<?php

declare(strict_types=1);

namespace App\Cash\MessageHandler;

use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use App\Cash\Message\ApplyCashAutoRuleRunItem;
use App\Cash\Message\EnqueueCashAutoRuleRun;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class EnqueueCashAutoRuleRunHandler
{
    public function __construct(
        private Connection $db,
        private CashAutoRuleRunStore $runs,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(EnqueueCashAutoRuleRun $message): void
    {
        $run = $this->db->transactional(fn (): ?array => $this->runs->find($message->companyId, $message->runId, lock: true));
        if (null === $run || null === $run['confirmed_at']) {
            return;
        }

        $context = ['companyId' => $message->companyId, 'runId' => $message->runId];
        $this->logger->info('Cash auto rule run dispatch started', $context);
        $after = '00000000-0000-0000-0000-000000000000';
        $count = 0;
        while ([] !== ($ids = $this->runs->pendingAfter($message->companyId, $message->runId, $after))) {
            foreach ($ids as $after) {
                $this->bus->dispatch(new ApplyCashAutoRuleRunItem($message->companyId, $message->runId, $after));
                ++$count;
            }
        }
        $this->logger->info('Cash auto rule run dispatch finished', $context + ['count' => $count]);
    }
}
