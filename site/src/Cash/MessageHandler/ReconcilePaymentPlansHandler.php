<?php

declare(strict_types=1);

namespace App\Cash\MessageHandler;

use App\Cash\Application\PaymentPlan\ReconcilePaymentPlansAction;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Message\ReconcilePaymentPlansMessage;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class ReconcilePaymentPlansHandler
{
    public function __construct(
        private ReconcilePaymentPlansAction $action,
        private CashAutoRuleCommitBarrier $barrier,
        private Connection $db,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReconcilePaymentPlansMessage $message): void
    {
        $context = ['companyId' => $message->companyId, 'from' => $message->from, 'to' => $message->to, 'scopeSize' => count($message->ids)];
        $this->logger->info('Cash reconciliation started', $context);
        if (!$this->barrier->canProcess($this->db, $message)) {
            $this->logger->info('Cash reconciliation skipped until source commit', $context);

            return;
        }

        $count = $this->action->automatic($message->companyId, $message->from, $message->to, $message->ids);
        $this->logger->info('Cash reconciliation finished', $context + ['matched' => $count]);
    }
}
