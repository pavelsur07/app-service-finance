<?php

declare(strict_types=1);

namespace App\Deals\Repository;

use App\Company\Entity\Company;
use App\Deals\Entity\Deal;
use App\Deals\Service\DealFilter;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Ramsey\Uuid\UuidInterface;

/**
 * @extends ServiceEntityRepository<Deal>
 */
class DealRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Deal::class);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<Deal>
     */
    public function paymentTargets(string $companyId, string $party, array $ids): array
    {
        return $this->createQueryBuilder('d')
            ->addSelect('i')
            ->leftJoin('d.items', 'i')
            ->andWhere('d.company = :company AND d.counterparty = :party AND d.id IN (:ids)')
            ->andWhere("d.status = 'confirmed' AND (d.currency IS NULL OR d.currency = 'RUB')")
            ->setParameter('company', $companyId)
            ->setParameter('party', $party)
            ->setParameter('ids', $ids)
            ->orderBy('d.id')
            ->getQuery()->getResult();
    }

    public function findOneByIdForCompany(UuidInterface $id, Company $company): ?Deal
    {
        return $this->createQueryBuilder('deal')
            ->andWhere('deal.id = :id')
            ->andWhere('deal.company = :company')
            ->setParameter('id', $id->toString())
            ->setParameter('company', $company)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return Pagerfanta<Deal>
     */
    public function findListForCompany(Company $company, DealFilter $filter): Pagerfanta
    {
        $qb = $this->createQueryBuilder('deal')
            ->andWhere('deal.company = :company')
            ->setParameter('company', $company)
            ->orderBy('deal.recognizedAt', \SortDirection::Descending)
            ->addOrderBy('deal.createdAt', \SortDirection::Descending)
            ->addOrderBy('deal.id', \SortDirection::Descending);

        if ($filter->dateFrom) {
            $qb->andWhere('deal.recognizedAt >= :dateFrom')
                ->setParameter(
                    'dateFrom',
                    \DateTimeImmutable::createFromInterface($filter->dateFrom),
                    Types::DATE_IMMUTABLE
                );
        }

        if ($filter->dateTo) {
            $qb->andWhere('deal.recognizedAt <= :dateTo')
                ->setParameter(
                    'dateTo',
                    \DateTimeImmutable::createFromInterface($filter->dateTo),
                    Types::DATE_IMMUTABLE
                );
        }

        if ($filter->status) {
            $qb->andWhere('deal.status = :status')
                ->setParameter('status', $filter->status);
        }

        if ($filter->channel) {
            $qb->andWhere('deal.channel = :channel')
                ->setParameter('channel', $filter->channel);
        }

        if ($filter->counterparty) {
            $qb->andWhere('deal.counterparty = :counterparty')
                ->setParameter('counterparty', $filter->counterparty);
        }

        $pager = new Pagerfanta(new QueryAdapter($qb));
        // Страница за концом списка — пустая с прежним total: остров сам переходит на последнюю.
        $pager->setAllowOutOfRangePages(true);
        $pager->setMaxPerPage($filter->limit);
        $pager->setCurrentPage($filter->page);

        return $pager;
    }
}
