<?php

declare(strict_types=1);

namespace App\Finance\Repository;

use App\Company\Entity\Company;
use App\Finance\Entity\PLCategory;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Webmozart\Assert\Assert;

class PLCategoryRepository extends ServiceEntityRepository
{
    private const SORT_ORDER_STEP = 10;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PLCategory::class);
    }

    /**
     * Есть ли у компании хотя бы одна статья ОПиУ: базовое дерево получает только
     * компания без своих статей.
     */
    public function existsByCompanyId(string $companyId): bool
    {
        Assert::uuid($companyId);

        return null !== $this->createQueryBuilder('c')
            ->select('1')
            ->andWhere('IDENTITY(c.company) = :companyId')
            ->setParameter('companyId', $companyId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return PLCategory[]
     */
    public function findRootByCompany(Company $company): array
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.company = :company')
            ->andWhere('c.parent IS NULL')
            ->setParameter('company', $company)
            ->orderBy('c.sortOrder', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Дерево компании в DFS pre-order, братья по sortOrder.
     *
     * Один SELECT и сборка в памяти: обход через getChildren() стоил запроса
     * на каждый узел, включая листья.
     *
     * @return PLCategory[]
     */
    public function findTreeByCompany(Company $company): array
    {
        /** @var PLCategory[] $categories */
        $categories = $this->createQueryBuilder('c')
            ->andWhere('c.company = :company')
            ->setParameter('company', $company)
            ->orderBy('c.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('c.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $roots = [];
        $childrenByParentId = [];
        foreach ($categories as $category) {
            $parent = $category->getParent();
            if (null === $parent) {
                $roots[] = $category;
            } else {
                $childrenByParentId[(string) $parent->getId()][] = $category;
            }
        }

        $result = [];
        foreach ($roots as $root) {
            $this->collectTree($root, $childrenByParentId, $result);
        }

        return $result;
    }

    /**
     * @param array<string, PLCategory[]> $childrenByParentId
     * @param PLCategory[] $result
     */
    private function collectTree(PLCategory $category, array $childrenByParentId, array &$result): void
    {
        $result[] = $category;
        foreach ($childrenByParentId[(string) $category->getId()] ?? [] as $child) {
            $this->collectTree($child, $childrenByParentId, $result);
        }
    }

    /**
     * Статья и все её потомки — только статьи компании (чужой id даёт пустой список).
     *
     * @return list<string>
     */
    public function findSubtreeIds(string $companyId, string $categoryId): array
    {
        /** @var list<string> $ids */
        $ids = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'WITH RECURSIVE subtree AS (
                SELECT id FROM pl_categories WHERE id = :id AND company_id = :company
                UNION ALL
                SELECT c.id FROM pl_categories c JOIN subtree s ON c.parent_id = s.id WHERE c.company_id = :company
            ) SELECT id FROM subtree',
            ['id' => $categoryId, 'company' => $companyId],
        );

        return $ids;
    }

    /**
     * @return string[]
     */
    public function findCodesByCompany(Company $company): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('DISTINCT c.code AS code')
            ->andWhere('c.company = :company')
            ->andWhere('c.code IS NOT NULL')
            ->andWhere("c.code <> ''")
            ->setParameter('company', $company)
            ->orderBy('c.code', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): string => (string) $row['code'], $rows);
    }

    /**
     * Формулы категорий компании: id → формула. Нужны, чтобы увидеть ссылки,
     * которые ломает импорт, у категорий, которых в переносимом дереве нет.
     *
     * @return array<string, string>
     */
    public function findFormulasByCompany(Company $company): array
    {
        $rows = $this->createQueryBuilder('c')
            ->select('c.id AS id, c.formula AS formula')
            ->andWhere('c.company = :company')
            ->andWhere('c.formula IS NOT NULL')
            ->andWhere("c.formula <> ''")
            ->setParameter('company', $company)
            ->getQuery()
            ->getArrayResult();

        $formulas = [];
        foreach ($rows as $row) {
            $formulas[(string) $row['id']] = (string) $row['formula'];
        }

        return $formulas;
    }

    public function getNextSortOrder(Company $company, ?PLCategory $parent): int
    {
        $qb = $this->createQueryBuilder('c')
            ->select('MAX(c.sortOrder) as maxSortOrder')
            ->andWhere('c.company = :company')
            ->setParameter('company', $company);

        if ($parent) {
            $qb->andWhere('c.parent = :parent')
                ->setParameter('parent', $parent);
        } else {
            $qb->andWhere('c.parent IS NULL');
        }

        $maxSortOrder = $qb->getQuery()->getSingleScalarResult();
        $maxSortOrder = null !== $maxSortOrder ? (int) $maxSortOrder : null;

        return ($maxSortOrder ?? 0) + self::SORT_ORDER_STEP;
    }

    public function findOneForCompany(string $id, string $companyId): ?PLCategory
    {
        /** @var PLCategory|null $category */
        $category = $this->createQueryBuilder('c')
            ->andWhere('c.id = :id')
            ->andWhere('IDENTITY(c.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();

        return $category;
    }
}
