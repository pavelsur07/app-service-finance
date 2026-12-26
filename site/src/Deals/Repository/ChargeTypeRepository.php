<?php

declare(strict_types=1);

namespace App\Deals\Repository;

use App\Company\Entity\Company;
use App\Deals\Entity\ChargeType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ChargeType>
 */
class ChargeTypeRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ChargeType::class);
    }

    /** @return list<ChargeType> */
    public function findActiveByCompany(Company $company): array
    {
        return $this->createQueryBuilder('type')
            ->andWhere('type.company = :company')
            ->andWhere('type.isActive = true')
            ->orderBy('type.name', \SortDirection::Ascending)
            ->addOrderBy('type.id', \SortDirection::Ascending)
            ->setParameter('company', $company)
            ->getQuery()
            ->getResult();
    }

    public function findOneByIdForCompany(string $id, Company $company): ?ChargeType
    {
        return $this->createQueryBuilder('type')
            ->andWhere('type.id = :id')
            ->andWhere('type.company = :company')
            ->setParameter('id', $id)
            ->setParameter('company', $company)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneByCompanyAndCode(Company $company, string $code, ?string $excludeId = null): ?ChargeType
    {
        $queryBuilder = $this->createQueryBuilder('type')
            ->andWhere('type.company = :company')
            ->andWhere('type.code = :code')
            ->setParameter('company', $company)
            ->setParameter('code', $code);

        if (null !== $excludeId) {
            $queryBuilder
                ->andWhere('type.id <> :excludeId')
                ->setParameter('excludeId', $excludeId);
        }

        return $queryBuilder->getQuery()->getOneOrNullResult();
    }

    /** @return array{items:list<ChargeType>,counts:array{active:int,inactive:int}} */
    public function findListForCompany(string $companyId, ?bool $isActive, int $page, int $limit, ?string $kind, string $q): array
    {
        $queryBuilder = $this->createQueryBuilder('type')->where('type.company = :company')->setParameter('company', $companyId);
        if ('' !== trim($q)) {
            $queryBuilder->andWhere('LOCATE(LOWER(:q),LOWER(type.name)) > 0 OR LOCATE(LOWER(:q),LOWER(type.code)) > 0')->setParameter('q', trim($q));
        }
        if (null !== $kind) {
            $queryBuilder->andWhere('type.kind = :kind')->setParameter('kind', $kind);
        }
        $counts = ['active' => 0, 'inactive' => 0];
        $groups = (clone $queryBuilder)->select('type.isActive AS enabled, COUNT(type.id) AS n')->groupBy('type.isActive')->getQuery()->getArrayResult();
        foreach ($groups as $group) {
            $counts[$group['enabled'] ? 'active' : 'inactive'] = (int) $group['n'];
        }
        if (null !== $isActive) {
            $queryBuilder
                ->andWhere('type.isActive = :isActive')
                ->setParameter('isActive', $isActive);
        }

        $items = $queryBuilder->orderBy('type.name', \SortDirection::Ascending)->addOrderBy('type.id', \SortDirection::Ascending)
            ->setMaxResults($limit)->setFirstResult(($page - 1) * $limit)->getQuery()->getResult();

        return ['items' => $items, 'counts' => $counts];
    }
}
