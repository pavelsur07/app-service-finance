<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Doctrine;

use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

final readonly class CashAutoRuleCommitBarrier
{
    private const RETRY_DELAY_MS = 10000;

    public function canProcess(Connection $connection, ?string $producerTransactionId): bool
    {
        if (null === $producerTransactionId) {
            return true;
        }

        $status = $connection->fetchOne('SELECT pg_xact_status(CAST(? AS xid8))', [$producerTransactionId]);
        if ('in progress' === $status) {
            throw new RecoverableMessageHandlingException('Waiting for the Cash auto rule producer transaction to commit.', retryDelay: self::RETRY_DELAY_MS);
        }

        // PostgreSQL may discard the status of an old, finished transaction.
        return 'aborted' !== $status;
    }
}
