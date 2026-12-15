<?php

declare(strict_types=1);

namespace App\Company\Repository;

use App\Company\Entity\Company;
use App\Company\Entity\Counterparty;
use App\Company\Enum\CounterpartyType;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Counterparty>
 */
class CounterpartyRepository extends ServiceEntityRepository
{
    /** @param list<string> $ids
     * @return array<string,string>
     */
    public function getLabelsByIds(string $companyId, array $ids, bool $activeOnly = false, bool $forShare = false): array
    {
        if ([] === $ids) {
            return [];
        }
        $query = $this->createQueryBuilder('c')
            ->select('c.id, COALESCE(c.displayName,c.name) AS label')
            ->where('c.company = :company')
            ->andWhere('c.id IN (:ids)')
            ->setParameter('company', $companyId)
            ->setParameter('ids', $ids);
        if ($forShare) {
            // Архивные строки тоже влияют на снимок: восстановление делает их кандидатами.
            (clone $query)->select('c.id')->orderBy('c.id', \SortDirection::Ascending)
                ->getQuery()->setLockMode(LockMode::PESSIMISTIC_READ)->getScalarResult();
        }
        if ($activeOnly) {
            $query->andWhere('c.isArchived = false');
        }
        $rows = $query->getQuery()->getArrayResult();

        return array_column($rows, 'label', 'id');
    }

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Counterparty::class);
    }

    /**
     * Все контрагенты для пересчёта производных полей (CLI backfill, все компании).
     *
     * Намеренно без companyId — единственный кросс-компанийный метод репозитория.
     * Из HTTP-контекста вызывать нельзя: это обход изоляции по компании.
     *
     * @return iterable<Counterparty>
     *
     * @companyScopeExempt обход всех компаний консольной командой дозаполнения названий; из HTTP не вызывается
     */
    public function findAllForBackfill(): iterable
    {
        return $this->createQueryBuilder('c')
            ->orderBy('c.id', \SortDirection::Ascending)
            ->getQuery()
            ->toIterable();
    }

    /**
     * Список для выбора в формах: архивные не предлагаются, но уже выбранное
     * значение остаётся в списке — иначе правка старой операции молча потеряет
     * ссылку на архивного контрагента.
     *
     * @return list<Counterparty>
     */
    public function findSelectableByCompany(string $companyId, ?string $keepId = null, bool $includeArchived = false): array
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.company = :companyId')
            ->setParameter('companyId', $companyId)
            // По показанному названию: в списке выбора подписи — displayName ?? name.
            ->addSelect('COALESCE(c.displayName, c.name) AS HIDDEN shownName')
            ->orderBy('shownName', \SortDirection::Ascending);

        if (!$includeArchived && null === $keepId) {
            $qb->andWhere('c.isArchived = false');
        } elseif (!$includeArchived) {
            $qb->andWhere($qb->expr()->orX('c.isArchived = false', 'c.id = :keepId'))
                ->setParameter('keepId', $keepId);
        }

        /** @var list<Counterparty> $result */
        $result = $qb->getQuery()->getResult();

        return $result;
    }

    /**
     * Поиск по нормализованному ключу названия.
     *
     * ОПФ входит в ключ: «ООО "Балтийский лизинг"» и «АО "Балтийский лизинг"» —
     * разные юрлица с разными ИНН, и склеивать их нельзя (замер PROD 30.07.2026).
     * Условие по ОПФ строится ветвлением, а не через `:hint IS NULL`: PostgreSQL
     * не выводит тип параметра, использованного только в IS NULL.
     */
    public function findOneByNormalizedName(string $companyId, string $nameCore, ?string $legalFormHint): ?Counterparty
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.company = :companyId')
            ->setParameter('companyId', $companyId)
            ->andWhere('c.nameCore = :nameCore')
            ->setParameter('nameCore', $nameCore)
            ->orderBy('c.createdAt', \SortDirection::Ascending)
            ->setMaxResults(1);

        if (null === $legalFormHint) {
            $qb->andWhere('c.legalFormHint IS NULL');
        } else {
            $qb->andWhere('c.legalFormHint = :legalFormHint')->setParameter('legalFormHint', $legalFormHint);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Один контрагент строго в рамках компании.
     */
    public function findOneByIdAndCompany(string $id, string $companyId, bool $forUpdate = false): ?Counterparty
    {
        $query = $this->createQueryBuilder('c')
            ->andWhere('c.id = :id')
            ->setParameter('id', $id)
            ->andWhere('c.company = :companyId')
            ->setParameter('companyId', $companyId)
            ->setMaxResults(1)
            ->getQuery();
        if ($forUpdate) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(Query::HINT_REFRESH, true);
        }

        return $query->getOneOrNullResult();
    }

    public function findOneByInn(string $companyId, string $inn, ?string $exceptId = null): ?Counterparty
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.company = :companyId')
            ->setParameter('companyId', $companyId)
            ->andWhere('c.inn = :inn')
            ->setParameter('inn', $inn)
            ->setMaxResults(1);

        if (null !== $exceptId) {
            $qb->andWhere('c.id != :exceptId')->setParameter('exceptId', $exceptId);
        }

        return $qb->getQuery()->getOneOrNullResult();
    }

    /**
     * Список «Справочники → Контрагенты» для Pagerfanta: по названию, при равных — по id,
     * чтобы строки не переезжали между страницами.
     */
    public function createListQueryBuilder(Company $company, ?CounterpartyType $type, ?string $q, bool $showArchived): QueryBuilder
    {
        $qb = $this->createQueryBuilder('c')
            ->andWhere('c.company = :company')
            ->setParameter('company', $company);

        if ($type) {
            $qb->andWhere('c.type = :type')->setParameter('type', $type);
        }

        if ($q) {
            // mb_strtolower: strtolower с PHP 8.2 понижает только ASCII, а LOWER() в Postgres —
            // и кириллицу, поэтому «Альфа» не находила «Альфа-Снаб».
            $qb->andWhere('LOWER(c.name) LIKE :q OR c.inn LIKE :q')
               ->setParameter('q', '%'.mb_strtolower($q, 'UTF-8').'%');
        }

        if (!$showArchived) {
            $qb->andWhere('c.isArchived = false');
        }

        return $qb
            ->addOrderBy('c.name', \SortDirection::Ascending)
            ->addOrderBy('c.id', \SortDirection::Ascending);
    }

    /**
     * Сколько архивных среди найденных по тем же фильтрам — для подписи «из них в архиве K»:
     * на странице видна только её часть.
     */
    public function countArchivedInList(Company $company, ?CounterpartyType $type, ?string $q): int
    {
        return (int) $this->createListQueryBuilder($company, $type, $q, true)
            ->select('COUNT(c.id)')
            ->andWhere('c.isArchived = true')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }
}
