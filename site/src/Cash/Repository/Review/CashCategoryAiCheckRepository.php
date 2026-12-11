<?php

declare(strict_types=1);

namespace App\Cash\Repository\Review;

use App\Cash\Entity\Review\CashCategoryAiCheck;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Webmozart\Assert\Assert;

/**
 * @extends ServiceEntityRepository<CashCategoryAiCheck>
 */
final class CashCategoryAiCheckRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashCategoryAiCheck::class);
    }

    public function hasWaitingSince(string $companyId, \DateTimeImmutable $since): bool
    {
        Assert::uuid($companyId);

        return [] !== $this->createQueryBuilder('c')
            ->select('1')
            ->where('c.companyId = :companyId AND c.answeredAt IS NULL AND c.requestedAt > :since')
            ->setParameter('companyId', $companyId)
            ->setParameter('since', $since)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();
    }

    /** @return list<CashCategoryAiCheck> */
    public function findWaitingByTask(string $companyId, string $taskId): array
    {
        Assert::uuid($companyId);
        Assert::uuid($taskId);

        return $this->findBy(['companyId' => $companyId, 'taskId' => $taskId, 'answeredAt' => null]);
    }

    /**
     * @param list<string> $transactionIds
     *
     * @return array<string, CashCategoryAiCheck> по ID операции
     */
    public function findByTransactions(string $companyId, array $transactionIds): array
    {
        Assert::uuid($companyId);
        $checks = [];
        foreach ($this->findBy(['companyId' => $companyId, 'transactionId' => $transactionIds]) as $check) {
            $checks[$check->getTransactionId()] = $check;
        }

        return $checks;
    }
}
