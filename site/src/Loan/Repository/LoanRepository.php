<?php

declare(strict_types=1);

namespace App\Loan\Repository;

use App\Company\Entity\Company;
use App\Loan\Entity\Loan;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Loan>
 */
class LoanRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Loan::class);
    }

    /**
     * @return list<Loan>
     */
    public function findActiveByCompany(Company $company): array
    {
        /** @var list<Loan> $result */
        $result = $this->createQueryBuilder('loan')
            ->where('loan.company = :company')
            ->andWhere('loan.status = :status')
            ->orderBy('loan.startDate', \SortDirection::Ascending)
            ->addOrderBy('loan.createdAt', \SortDirection::Ascending)
            ->setParameter('company', $company)
            ->setParameter('status', 'active')
            ->getQuery()
            ->getResult();

        return $result;
    }

    public function findOneForCompany(string $id, string $companyId): ?Loan
    {
        /** @var Loan|null $loan */
        $loan = $this->createQueryBuilder('loan')
            ->where('loan.id = :id')
            ->andWhere('IDENTITY(loan.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();

        return $loan;
    }
}
