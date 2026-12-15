<?php

declare(strict_types=1);

namespace App\Cash\Repository\Transaction;

use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransactionAutoRule;
use App\Cash\Entity\Transaction\CashTransactionAutoRuleCondition;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleAction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;

/**
 * @extends ServiceEntityRepository<CashTransactionAutoRule>
 */
class CashTransactionAutoRuleRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashTransactionAutoRule::class);
    }

    public function findOneByIdAndCompanyId(string $id, string $companyId): ?CashTransactionAutoRule
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.id = :id')
            ->andWhere('IDENTITY(r.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function countByCompany(Company $company): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->andWhere('r.company = :company')
            ->setParameter('company', $company)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<CashflowCategory> $categories фильтр по статье (со вложенными); пустой — без фильтра
     *
     * @return Pagerfanta<CashTransactionAutoRule>
     */
    public function paginateByCompany(
        Company $company,
        ?CashTransactionAutoRuleAction $action,
        ?CashTransactionAutoRuleOperationType $operationType,
        array $categories,
        ?string $search,
        ?bool $isActive,
        int $page,
        int $perPage,
    ): Pagerfanta {
        $pager = new Pagerfanta(new QueryAdapter($this->createFilteredQueryBuilder(
            $company,
            $action,
            $operationType,
            $categories,
            $search,
            $isActive,
        )));
        $pager->setMaxPerPage($perPage);
        $pager->setAllowOutOfRangePages(true);
        // Страница за пределами диапазона прижимается к последней: иначе ?page=999
        // показывал бы «ничего не найдено» рядом с ненулевым счётчиком.
        $pager->setCurrentPage(min(max(1, $page), max(1, $pager->getNbPages())));

        return $pager;
    }

    /**
     * Догружает одним запросом всё, что строка списка показывает: условия с их контрагентом и счётом,
     * статью (с вложенными), контрагента и проект правила. Сущности страницы уже в identity map — запрос
     * инициализирует их связи, без запроса на каждое правило.
     *
     * @param array<CashTransactionAutoRule> $rules
     */
    public function loadListDetails(Company $company, array $rules): void
    {
        if ([] === $rules) {
            return;
        }
        $this->createQueryBuilder('r')
            ->select('r', 'condition', 'conditionCounterparty', 'conditionAccount', 'category', 'categoryChildren', 'counterparty', 'project')
            ->leftJoin('r.conditions', 'condition')
            ->leftJoin('condition.counterparty', 'conditionCounterparty')
            ->leftJoin('condition.moneyAccount', 'conditionAccount')
            ->leftJoin('r.cashflowCategory', 'category')
            // Предупреждение о статье с вложенными (CashTransactionAutoRuleTargetValidator::categoryIssue) читает её детей.
            ->leftJoin('category.children', 'categoryChildren')
            ->leftJoin('r.counterparty', 'counterparty')
            ->leftJoin('r.projectDirection', 'project')
            ->andWhere('r.company = :company')
            ->andWhere('r IN (:rules)')
            ->setParameter('company', $company)
            ->setParameter('rules', $rules)
            ->addOrderBy('condition.id', \SortDirection::Ascending) // постоянный порядок условий в строке
            ->getQuery()
            ->getResult();
    }

    /** @param list<CashflowCategory> $categories */
    private function createFilteredQueryBuilder(
        Company $company,
        ?CashTransactionAutoRuleAction $action = null,
        ?CashTransactionAutoRuleOperationType $operationType = null,
        array $categories = [],
        ?string $search = null,
        ?bool $isActive = null,
    ): QueryBuilder {
        // Список показывается в порядке появления правил: чем позже создано, тем ниже.
        // На порядок применения это не влияет — там priority, см. findActiveByCompany().
        // created_at хранится с точностью до секунды, поэтому у правил одной секунды
        // порядок доопределяется по id.
        $qb = $this->createQueryBuilder('r')
            ->leftJoin('r.conditions', 'conditions')
            ->addSelect('conditions')
            ->andWhere('r.company = :company')
            ->setParameter('company', $company)
            ->orderBy('r.createdAt', \SortDirection::Ascending)
            ->addOrderBy('r.id', \SortDirection::Ascending);

        if ($action) {
            $qb->andWhere('r.action = :action')->setParameter('action', $action);
        }

        if ($operationType) {
            $qb->andWhere('r.operationType = :operationType')
                ->setParameter('operationType', $operationType);
        }

        if ([] !== $categories) {
            $qb->andWhere('r.cashflowCategory IN (:categories)')->setParameter('categories', $categories);
        }

        if (true === $isActive) {
            $qb->andWhere('r.isActive = true OR r.suggestionOnly = true');
        } elseif (false === $isActive) {
            $qb->andWhere('r.isActive = false AND r.suggestionOnly = false');
        }

        $search = null === $search ? '' : trim($search);
        if ('' !== $search) {
            // Условия проверяются подзапросом, а не join'ом: у правила с тремя
            // подходящими условиями join размножил бы строку и сломал бы счётчик
            // пагинации. Служебные символы LIKE экранируются, иначе запрос «100%»
            // нашёл бы вообще всё.
            $conditionMatch = $this->getEntityManager()->createQueryBuilder()
                ->select('1')
                ->from(CashTransactionAutoRuleCondition::class, 'c')
                ->leftJoin('c.counterparty', 'ccp')
                ->where('c.autoRule = r')
                ->andWhere('LOWER(c.value) LIKE :search OR LOWER(ccp.name) LIKE :search');

            $qb->leftJoin('r.counterparty', 'cp')
                ->andWhere($qb->expr()->orX(
                    'LOWER(r.name) LIKE :search',
                    'LOWER(cp.name) LIKE :search',
                    $qb->expr()->exists($conditionMatch->getDQL()),
                ))
                ->setParameter('search', '%'.mb_strtolower(addcslashes($search, '%_\\'), 'UTF-8').'%');
        }

        return $qb;
    }

    /**
     * @return CashTransactionAutoRule[]
     */
    public function findActiveByCompany(Company $company): array
    {
        return $this->rulesWithConditions((string) $company->getId())
            ->andWhere('r.isActive = true')
            ->getQuery()
            ->getResult();
    }

    /** @return list<CashTransactionAutoRule> */
    public function findActiveForDirection(string $companyId, CashDirection $direction): array
    {
        return $this->rulesWithConditions($companyId)
            ->andWhere('r.isActive = true')
            ->andWhere('r.operationType IN (:matchingDirections)')
            ->setParameter('matchingDirections', [CashTransactionAutoRuleOperationType::ANY->value, $direction->value])
            ->getQuery()
            ->getResult();
    }

    /** @return list<CashTransactionAutoRule> */
    public function findSuggestionsByCompany(Company $company): array
    {
        return $this->rulesWithConditions((string) $company->getId())
            ->andWhere('r.suggestionOnly = true')
            ->getQuery()
            ->getResult();
    }

    private function rulesWithConditions(string $companyId): QueryBuilder
    {
        return $this->createQueryBuilder('r')
            ->andWhere('r.company = :companyId')
            ->setParameter('companyId', $companyId)
            ->leftJoin('r.conditions', 'conditions')
            ->leftJoin('conditions.counterparty', 'conditionCounterparty')
            ->leftJoin('conditions.moneyAccount', 'conditionAccount')
            ->leftJoin('r.cashflowCategory', 'cashflowCategory')
            ->leftJoin('r.projectDirection', 'projectDirection')
            ->leftJoin('r.counterparty', 'counterparty')
            ->addSelect('conditions', 'conditionCounterparty', 'conditionAccount', 'cashflowCategory', 'projectDirection', 'counterparty')
            ->orderBy('r.priority', \SortDirection::Descending)
            ->addOrderBy('r.id', \SortDirection::Ascending);
    }

    /**
     * @companyScopeExempt разовое назначение ЦФО из CLI (`AssignGeneralCfoToCashAutoRulesCommand`) обходит правила всех компаний
     *
     * @return list<CashTransactionAutoRule>
     */
    public function findActiveGeneralProjectTargetsWithoutCfo(): array
    {
        /** @var list<CashTransactionAutoRule> $rules */
        $rules = $this->createQueryBuilder('rule')
            ->innerJoin('rule.company', 'company')
            ->innerJoin('rule.projectDirection', 'project')
            ->addSelect('company', 'project')
            ->andWhere('rule.isActive = true')
            ->andWhere('rule.responsibilityCenterId IS NULL')
            ->andWhere('project.systemCode = :projectCode')
            ->setParameter('projectCode', ProjectDirection::CODE_GENERAL)
            ->orderBy('company.id', \SortDirection::Ascending)
            ->addOrderBy('rule.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $rules;
    }
}
