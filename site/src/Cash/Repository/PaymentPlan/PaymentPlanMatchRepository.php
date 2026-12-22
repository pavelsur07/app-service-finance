<?php

declare(strict_types=1);

namespace App\Cash\Repository\PaymentPlan;

use App\Cash\Entity\PaymentPlan\PaymentPlanMatch;
use App\Cash\Entity\Transaction\CashTransaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PaymentPlanMatch>
 */
class PaymentPlanMatchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PaymentPlanMatch::class);
    }

    public function findOneByTransactionAndCompanyId(CashTransaction $transaction, string $companyId): ?PaymentPlanMatch
    {
        return $this->createQueryBuilder('planMatch')
            ->andWhere('planMatch.transaction = :transaction')
            ->andWhere('IDENTITY(planMatch.company) = :companyId')
            ->setParameter('transaction', $transaction)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param list<string> $transactionIds
     *
     * @return list<PaymentPlanMatch>
     */
    public function findByTransactionIdsAndCompanyId(array $transactionIds, string $companyId): array
    {
        if ([] === $transactionIds) {
            return [];
        }

        /** @var list<PaymentPlanMatch> $matches */
        $matches = $this->createQueryBuilder('planMatch')
            ->andWhere('IDENTITY(planMatch.transaction) IN (:transactionIds)')
            ->andWhere('IDENTITY(planMatch.company) = :companyId')
            ->setParameter('transactionIds', $transactionIds, ArrayParameterType::STRING)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getResult();

        return $matches;
    }
}
