<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Doctrine;

use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\Message\ReconcilePaymentPlansMessage;
use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final readonly class CashAutoRuleCommitBarrier
{
    private const RETRY_DELAY_MS = 10000;

    public function __construct(private MessageBusInterface $bus)
    {
    }

    public function canProcess(Connection $connection, ApplyAutoRulesForTransaction|EnqueueAutoRulesForRange|ReconcilePaymentPlansMessage $message): bool
    {
        if (null === $message->producerTransactionId) {
            return true;
        }

        $status = $connection->fetchOne('SELECT pg_xact_status(CAST(? AS xid8))', [$message->producerTransactionId]);
        if ('in progress' === $status) {
            // Waiting for the source commit consumes no processing retries.
            $this->bus->dispatch($message, [new DelayStamp(self::RETRY_DELAY_MS)]);

            return false;
        }

        if (null === $status && $message instanceof EnqueueAutoRulesForRange) {
            // An expired XID cannot authorize a range. Preserve the originating operation's delivery.
            if (null !== $message->producerCashTransactionId) {
                $this->bus->dispatch(new ApplyAutoRulesForTransaction(
                    $message->producerCashTransactionId,
                    $message->companyId,
                    $message->createdAt ?? new \DateTimeImmutable('@0'),
                    $message->correlationId,
                    $message->mode,
                    $message->initiatedByUserId,
                ));
            }

            return false;
        }

        return 'aborted' !== $status;
    }
}
