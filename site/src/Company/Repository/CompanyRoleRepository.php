<?php

declare(strict_types=1);

namespace App\Company\Repository;

use App\Company\Entity\Company;
use App\Company\Entity\CompanyRole;
use App\Company\Security\SystemCompanyRoles;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CompanyRole>
 */
class CompanyRoleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CompanyRole::class);
    }

    public function createAssignableForCompanyQueryBuilder(Company $company): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.company IS NULL OR r.company = :company')
            ->andWhere('r.id != :ownerId')
            ->setParameter('company', $company)
            ->setParameter('ownerId', SystemCompanyRoles::OWNER_ID)
            ->orderBy('r.name', \SortDirection::Ascending);
    }

    /**
     * @return list<CompanyRole>
     */
    public function findAssignableForCompany(Company $company): array
    {
        return $this->createAssignableForCompanyQueryBuilder($company)
            ->getQuery()
            ->getResult();
    }

    /**
     * Шаблон компании с таким именем, кроме самого редактируемого.
     * Системные шаблоны (`company IS NULL`) в проверку не попадают: их имена
     * фиксированы seed'ом, а компания их не редактирует.
     *
     * Сравнение регистронезависимое и совпадает с частичным индексом
     * `uniq_company_role_company_name`, который построен по `(company_id, LOWER(name))`.
     * Проверка нужна для понятного сообщения в форме; окончательное слово за индексом,
     * его нарушение при гонке ловит SaveCompanyRoleAction.
     */
    public function findOneByCompanyAndName(Company $company, string $name, ?string $exceptRoleId = null): ?CompanyRole
    {
        $qb = $this->createQueryBuilder('r')
            ->andWhere('r.company = :company')
            ->andWhere('LOWER(r.name) = LOWER(:name)')
            ->setParameter('company', $company)
            ->setParameter('name', $name)
            ->setMaxResults(1);

        if (null !== $exceptRoleId) {
            $qb->andWhere('r.id != :exceptId')->setParameter('exceptId', $exceptRoleId);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /** Шаблон, который компания может редактировать: только её собственный, не системный. */
    public function findEditableForCompany(string $id, string $companyId): ?CompanyRole
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.id = :id')
            ->andWhere('IDENTITY(r.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @companyScopeExempt системные шаблоны (`company IS NULL`) общие для всех компаний
     */
    public function findSystemRole(string $id): ?CompanyRole
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.id = :id')
            ->andWhere('r.company IS NULL')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** Шаблон, который можно назначить в компании: её собственный или системный, кроме владельца. */
    public function findAssignableForCompanyById(string $id, string $companyId): ?CompanyRole
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.id = :id')
            ->andWhere('r.company IS NULL OR IDENTITY(r.company) = :companyId')
            ->andWhere('r.id != :ownerId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->setParameter('ownerId', SystemCompanyRoles::OWNER_ID)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
