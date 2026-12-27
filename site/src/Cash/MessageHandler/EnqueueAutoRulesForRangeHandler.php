<?php

declare(strict_types=1);

namespace App\Cash\MessageHandler;

use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Infrastructure\Doctrine\CashAutoRuleCommitBarrier;
use App\Cash\Message\ApplyAutoRulesForTransaction;
use App\Cash\Message\EnqueueAutoRulesForRange;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final class EnqueueAutoRulesForRangeHandler
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly CashTransactionRepository $transactionRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly CashAutoRuleCommitBarrier $commitBarrier,
    ) {
    }

    public function __invoke(EnqueueAutoRulesForRange $message): void
    {
        if (!$this->commitBarrier->canProcess($this->entityManager->getConnection(), $message)) {
            return;
        }

        $startTime = microtime(true);
        $correlationId = $message->correlationId ?? Uuid::uuid7()->toString();

        $company = $this->entityManager->getReference(Company::class, $message->companyId);

        $qb = $this->transactionRepository->createQueryBuilder('t')
            ->select('t.id AS transactionId')
            ->where('t.company = :company')
            ->andWhere('t.deletedAt IS NULL')
            ->andWhere('NOT EXISTS (SELECT tr.id FROM '.CashTransfer::class.' tr WHERE tr.company = :company AND (tr.sourceTransaction = t OR tr.targetTransaction = t))')
            ->setParameter('company', $company)
            ->orderBy('t.occurredAt', \SortDirection::Ascending);

        $lockBefore = $company->getFinanceLockBefore();
        if (null !== $lockBefore) {
            $qb
                ->andWhere('t.occurredAt >= :lockBefore')
                ->setParameter('lockBefore', $lockBefore->setTime(0, 0));
        }

        if ($message->from instanceof \DateTimeImmutable) {
            $qb
                ->andWhere('t.occurredAt >= :from')
                ->setParameter('from', $message->from->setTime(0, 0, 0));
        }

        if ($message->to instanceof \DateTimeImmutable) {
            $qb
                ->andWhere('t.occurredAt <= :to')
                ->setParameter('to', $message->to->setTime(23, 59, 59));
        }

        if (null !== $message->moneyAccountIds && [] !== $message->moneyAccountIds) {
            $qb
                ->andWhere('t.moneyAccount IN (:accounts)')
                ->setParameter('accounts', $message->moneyAccountIds);
        }

        $enqueued = 0;
        foreach ($qb->getQuery()->toIterable([], Query::HYDRATE_SCALAR) as $row) {
            $this->bus->dispatch(new ApplyAutoRulesForTransaction(
                (string) $row['transactionId'],
                $message->companyId,
                $message->createdAt ?? new \DateTimeImmutable('@0'),
                $correlationId,
                $message->mode,
                $message->initiatedByUserId,
            ));

            ++$enqueued;
        }

        $this->logger->info('Cash auto rules enqueue completed', [
            'companyId' => $message->companyId,
            'correlationId' => $correlationId,
            'selected' => $enqueued,
            'enqueued' => $enqueued,
            'from' => $message->from?->format(\DATE_ATOM),
            'to' => $message->to?->format(\DATE_ATOM),
            'moneyAccountIds' => $message->moneyAccountIds,
            'mode' => $message->mode->value,
            'initiatedByUserId' => $message->initiatedByUserId,
            'durationMs' => (int) ((microtime(true) - $startTime) * 1000),
        ]);

        $this->entityManager->clear();
    }
}
