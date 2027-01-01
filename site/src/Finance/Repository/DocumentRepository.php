<?php

declare(strict_types=1);

namespace App\Finance\Repository;

use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\FiatCurrency;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\DTO\DocumentForeignOperationDTO;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\DTO\DocumentListTotalsDTO;
use App\Finance\Entity\Document;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PlNature;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;

class DocumentRepository extends ServiceEntityRepository
{
    /** Возврат, как DocumentPlContribution::isRefund(): деньги пришли по расходной статье или ушли по доходной. */
    private const IS_REFUND = "((d.type = 'DEAL_SALE' AND d.source = 'deals' AND sumOp.amount < 0) OR (sumOp.amount > 0 AND ((ct.direction = 'INFLOW' AND sumCategory.flow = :expense) OR (ct.direction = 'OUTFLOW' AND sumCategory.flow = :income))))";

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Document::class);
    }

    /** @return list<array{id:string,day:string,amount:string,currency:string}> */
    public function salaryCashDocuments(string $companyId): array
    {
        /** @var list<array{id:string,day:string,amount:string,currency:string}> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(<<<'SQL'
            WITH RECURSIVE salary(id) AS (
                SELECT id FROM cashflow_categories WHERE company_id=? AND group_code='OP_OUT_SALARY'
                UNION
                SELECT c.id FROM cashflow_categories c JOIN salary p ON c.parent_id=p.id WHERE c.company_id=?
            )
            SELECT d.id, d.date::date AS day, SUM(o.amount)::text AS amount, t.currency
            FROM documents d
            JOIN document_operations o ON o.document_id=d.id
            JOIN cash_transaction t ON t.id=d.cash_transaction_id AND t.company_id=d.company_id
            WHERE d.company_id=? AND d.deleted_at IS NULL AND d.status='ACTIVE'
                AND EXISTS (SELECT 1 FROM cash_transaction_split s JOIN salary ON salary.id=s.cashflow_category_id
                    WHERE s.company_id=d.company_id AND s.cash_transaction_id=t.id)
            GROUP BY d.id, t.currency ORDER BY d.date DESC, d.id
            SQL, [$companyId, $companyId, $companyId]);

        return $rows;
    }

    /**
     * Действующие документы по дате и id; строки, статьи и оплата — вместе с ними.
     * Сверка читает так всю историю порциями, поэтому загруженное здесь после `$map` отсоединяется;
     * то, что вызывающий код держал раньше, остаётся под управлением EntityManager.
     *
     * @template T
     *
     * @param list<string>|null $ids null — все документы периода
     * @param \Closure(list<Document>): list<T> $map
     *
     * @return list<T>
     */
    public function mapActiveForAccruals(string $companyId, string $from, string $to, ?array $ids, ?string $afterDate, ?string $afterId, ?int $limit, \Closure $map): array
    {
        if ([] === $ids) {
            return [];
        }
        $filter = null === $ids ? '' : ' AND d.id IN (:ids)';
        $parameters = ['company' => $companyId, 'start' => $from, 'end' => $to];
        if (null !== $ids) {
            $parameters['ids'] = $ids;
        }
        if (null !== $afterDate && null !== $afterId) {
            $filter .= ' AND (d.date::date, d.id) > (:afterDate, :afterId)';
            $parameters += ['afterDate' => $afterDate, 'afterId' => $afterId];
        }
        $limited = null === $limit ? '' : ' LIMIT '.max(1, $limit);
        // LIMIT по документам: у выборки с присоединёнными строками он отсёк бы часть строк последнего документа.
        $found = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            "SELECT d.id, d.date::date AS day FROM documents d WHERE d.company_id = :company AND d.deleted_at IS NULL AND d.status = 'ACTIVE' AND d.date >= :start::date AND d.date < :end::date + 1{$filter} ORDER BY d.date::date, d.id{$limited}",
            $parameters,
            null === $ids ? [] : ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        );
        if ([] === $found) {
            return [];
        }
        $em = $this->getEntityManager();
        $held = [];
        foreach ([Document::class, DocumentOperation::class, CashTransaction::class] as $class) {
            foreach ($em->getUnitOfWork()->getIdentityMap()[$class] ?? [] as $entity) {
                $held[spl_object_id($entity)] = true;
            }
        }
        /** @var list<Document> $documents */
        $documents = $this->createQueryBuilder('d')
            ->addSelect('o', 'c', 't')
            ->leftJoin('d.operations', 'o')
            ->leftJoin('o.category', 'c')
            ->leftJoin('d.cashTransaction', 't')
            ->where('d.company = :company')
            ->andWhere('d.id IN (:ids)')
            ->setParameter('company', $companyId)
            ->setParameter('ids', array_keys($found))
            ->getQuery()
            ->getResult();
        $order = array_flip(array_keys($found));
        usort($documents, static fn (Document $a, Document $b): int => $order[$a->getId()] <=> $order[$b->getId()]);

        // Дату сменили между запросами: курсор порции не должен перескочить. Такой документ отметит очередь.
        $page = null === $limit ? $documents : array_values(array_filter($documents, static fn (Document $d): bool => $d->getDate()->format('Y-m-d') === $found[$d->getId()]));
        $result = $map($page);
        foreach ($documents as $document) {
            if (isset($held[spl_object_id($document)])) {
                continue;
            }
            foreach (array_filter([$document, $document->getCashTransaction(), ...$document->getOperations()]) as $entity) {
                if (!isset($held[spl_object_id($entity)])) {
                    $em->detach($entity);
                }
            }
        }

        return $result;
    }

    /** @param string[] $categoryIds */
    public function hasDealFlowConflict(string $companyId, array $categoryIds): bool
    {
        return (bool) $this->getEntityManager()->getConnection()->fetchOne(<<<'SQL'
            SELECT 1 FROM documents d JOIN document_operations o ON o.document_id=d.id
            WHERE d.company_id=? AND o.category_id IN (?) AND d.deleted_at IS NULL AND d.status='ACTIVE'
              AND (d.source='deals' OR EXISTS (
                SELECT 1 FROM deal_cost_allocations a WHERE a.company_id=d.company_id
                  AND a.document_id=d.id AND a.operation_id=o.id AND a.detached_at IS NULL
              )) LIMIT 1
            SQL, [$companyId, $categoryIds], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING]);
    }

    /** @param string[] $categoryIds */
    public function hasRefundConflictForFlows(string $companyId, array $categoryIds, ?PLFlow $preview = null): bool
    {
        return (bool) $this->getEntityManager()->getConnection()->fetchOne(<<<'SQL'
            SELECT 1 FROM documents d
            JOIN document_operations o ON o.document_id = d.id
            JOIN pl_categories c ON c.company_id = d.company_id AND c.id = o.category_id
            JOIN cash_transaction t ON t.company_id = d.company_id AND t.id = d.cash_transaction_id
            WHERE d.company_id = ? AND d.deleted_at IS NULL AND d.status = 'ACTIVE'
              AND d.type <> 'marketplace_pl' AND c.id IN (?)
              AND (EXISTS (SELECT 1 FROM cash_refund r WHERE r.company_id = d.company_id AND t.id IN (r.original_id, r.refund_id))
                OR (o.amount > 0 AND
                    ((t.direction = 'INFLOW' AND COALESCE(?,c.flow) = 'EXPENSE') OR (t.direction = 'OUTFLOW' AND COALESCE(?,c.flow) = 'INCOME'))))
            LIMIT 1
            SQL, [$companyId, $categoryIds, $preview?->value, $preview?->value], [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ArrayParameterType::STRING]);
    }

    public function hasStoredRefund(string $companyId, string $documentId): bool
    {
        return (bool) $this->createQueryBuilder('d')
            ->select('COUNT(sumOp.id)')
            ->leftJoin('d.cashTransaction', 'ct', Join::WITH, 'IDENTITY(ct.company) = :companyId')
            ->innerJoin('d.operations', 'sumOp')
            ->innerJoin('sumOp.category', 'sumCategory', Join::WITH, 'IDENTITY(sumCategory.company) = :companyId')
            ->where('IDENTITY(d.company) = :companyId AND d.id = :id AND d.type <> :marketplace')
            ->andWhere(self::IS_REFUND)
            ->setParameter('companyId', $companyId)
            ->setParameter('id', $documentId)
            ->setParameter('marketplace', DocumentType::MARKETPLACE_PL)
            ->setParameter('income', PLFlow::INCOME)
            ->setParameter('expense', PLFlow::EXPENSE)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * @return Pagerfanta<Document>
     */
    public function findByCompany(string $companyId, DocumentListDTO $dto): Pagerfanta
    {
        $allowedLimits = [20, 30, 50];
        $limit = in_array($dto->limit, $allowedLimits, true) ? $dto->limit : $allowedLimits[0];
        $page = max(1, $dto->page);

        // Операции и их категории читает сам шаблон списка, когда считает доход и расход
        // по строкам документа. Без fetch-join каждая строка списка добавляет свои запросы.
        $queryBuilder = $this->createFilteredQueryBuilder($companyId, $dto)
            ->addSelect('pd')
            ->addSelect('cp')
            ->addSelect('op')
            ->addSelect('opCategory')
            ->addSelect('opProject')
            ->addSelect('opCounterparty')
            ->addSelect('ct')
            ->leftJoin('d.projectDirection', 'pd', Join::WITH, 'IDENTITY(pd.company) = :companyId')
            ->leftJoin('d.operations', 'op')
            // Справочники — только своей компании (см. createFilteredQueryBuilder).
            ->leftJoin('op.category', 'opCategory', Join::WITH, 'IDENTITY(opCategory.company) = :companyId')
            ->leftJoin('op.projectDirection', 'opProject', Join::WITH, 'IDENTITY(opProject.company) = :companyId')
            ->leftJoin('op.counterparty', 'opCounterparty', Join::WITH, 'IDENTITY(opCounterparty.company) = :companyId')
            ->orderBy('d.date', \SortDirection::Descending)
            // Одной даты мало: при равных датах порядок не определён, и один документ
            // может попасть на две страницы, а другой — ни на одну.
            ->addOrderBy('d.id', \SortDirection::Ascending);

        $pager = new Pagerfanta(new QueryAdapter($queryBuilder));
        $pager->setMaxPerPage($limit);
        $pager->setCurrentPage($page);

        return $pager;
    }

    /**
     * Итог по всей выборке фильтра, а не по странице: число документов и операций, доход,
     * расход и результат — отдельно по валютам (валютные в рубли добавляет
     * DocumentRubValuation::addForeign() по listForeignOperations()). Правила — как у регистра ОПиУ и DocumentPlContribution:
     * операция без статьи не входит; природа — flow статьи, у статьи NONE — знак суммы;
     * обычный документ — модуль каждой операции; marketplace_pl — значение для отчёта
     * (доход +, расход −): в доход amount, в расход −amount, без модуля.
     *
     * Компания — отдельным параметром: ограничение берётся из него, а не из DTO.
     */
    public function summarizeByCompany(string $companyId, DocumentListDTO $dto): DocumentListTotalsDTO
    {
        $isIncome = '(sumCategory.flow = :income OR (sumCategory.flow = :none AND sumOp.amount > 0))';
        $isExpense = '(sumCategory.flow = :expense OR (sumCategory.flow = :none AND sumOp.amount < 0))';

        /** @var list<array{currency: string, documents: int|string, operations: int|string, incomeTotal: string|null, expenseTotal: string|null}> $plain */
        $plain = $this->createFilteredQueryBuilder($companyId, $dto)
            ->select("COALESCE(ct.currency, 'RUB') AS currency")
            ->addSelect('COUNT(DISTINCT d.id) AS documents')
            ->addSelect('COUNT(sumOp.id) AS operations')
            ->addSelect(sprintf('SUM(CASE WHEN d.type <> :marketplace AND %s THEN (CASE WHEN %s THEN -ABS(sumOp.amount) ELSE ABS(sumOp.amount) END) ELSE 0 END) AS incomeTotal', $isIncome, self::IS_REFUND))
            ->addSelect(sprintf('SUM(CASE WHEN d.type <> :marketplace AND %s THEN (CASE WHEN %s THEN -ABS(sumOp.amount) ELSE ABS(sumOp.amount) END) ELSE 0 END) AS expenseTotal', $isExpense, self::IS_REFUND))
            ->leftJoin('d.operations', 'sumOp')
            ->leftJoin('sumOp.category', 'sumCategory', Join::WITH, 'IDENTITY(sumCategory.company) = :companyId')
            ->groupBy('currency')
            ->setParameter('income', PLFlow::INCOME)
            ->setParameter('expense', PLFlow::EXPENSE)
            ->setParameter('none', PLFlow::NONE)
            ->setParameter('marketplace', DocumentType::MARKETPLACE_PL)
            ->getQuery()
            ->getScalarResult();

        /** @var list<array{currency: string, bucket: string, signedTotal: string}> $marketplace */
        $marketplace = $this->createFilteredQueryBuilder($companyId, $dto)
            ->select("COALESCE(ct.currency, 'RUB') AS currency")
            ->addSelect(sprintf("CASE WHEN %s THEN 'INCOME' ELSE 'EXPENSE' END AS bucket", $isIncome))
            ->addSelect('SUM(sumOp.amount) AS signedTotal')
            ->innerJoin('d.operations', 'sumOp')
            ->innerJoin('sumOp.category', 'sumCategory', Join::WITH, 'IDENTITY(sumCategory.company) = :companyId')
            ->andWhere('d.type = :marketplace')
            ->andWhere(sprintf('(%s OR %s)', $isIncome, $isExpense))
            ->groupBy('bucket')
            ->addGroupBy('currency')
            ->setParameter('income', PLFlow::INCOME)
            ->setParameter('expense', PLFlow::EXPENSE)
            ->setParameter('none', PLFlow::NONE)
            ->setParameter('marketplace', DocumentType::MARKETPLACE_PL)
            ->getQuery()
            ->getScalarResult();

        $marketplace = array_map(static fn (array $row): array => [
            'currency' => $row['currency'],
            'bucket' => $row['bucket'],
            'amount' => DocumentPlContribution::contribution(DocumentType::MARKETPLACE_PL, PlNature::from($row['bucket']), (string) $row['signedTotal']),
        ], $marketplace);

        return DocumentListTotalsDTO::fromAggregates($plain, $marketplace);
    }

    /**
     * Операции выборки с основанием в иностранной валюте — для пересчёта рублёвого итога по курсу
     * на дату оплаты. Отбор и природа — как у summarizeByCompany().
     * ponytail: по строке на операцию; станет тысячи валютных операций — группировать по валюте и дате.
     *
     * @return list<DocumentForeignOperationDTO>
     */
    public function listForeignOperations(string $companyId, DocumentListDTO $dto): array
    {
        $isIncome = '(sumCategory.flow = :income OR (sumCategory.flow = :none AND sumOp.amount > 0))';
        $isExpense = '(sumCategory.flow = :expense OR (sumCategory.flow = :none AND sumOp.amount < 0))';

        /** @var list<array{currency: string, paidOn: \DateTimeImmutable, amount: string, bucket: string, marketplace: int|string, refund: int|string}> $rows */
        $rows = $this->createFilteredQueryBuilder($companyId, $dto)
            ->select('ct.currency AS currency', 'ct.occurredAt AS paidOn', 'sumOp.amount AS amount')
            ->addSelect(sprintf("CASE WHEN %s THEN 'INCOME' ELSE 'EXPENSE' END AS bucket", $isIncome))
            ->addSelect('CASE WHEN d.type = :marketplace THEN 1 ELSE 0 END AS marketplace')
            ->addSelect(sprintf('CASE WHEN %s THEN 1 ELSE 0 END AS refund', self::IS_REFUND))
            ->innerJoin('d.operations', 'sumOp')
            ->innerJoin('sumOp.category', 'sumCategory', Join::WITH, 'IDENTITY(sumCategory.company) = :companyId')
            ->andWhere('ct.currency <> :rub')
            ->andWhere(sprintf('(%s OR %s)', $isIncome, $isExpense))
            ->setParameter('rub', FiatCurrency::RUB->value)
            ->setParameter('income', PLFlow::INCOME)
            ->setParameter('expense', PLFlow::EXPENSE)
            ->setParameter('none', PLFlow::NONE)
            ->setParameter('marketplace', DocumentType::MARKETPLACE_PL)
            ->getQuery()
            ->getArrayResult();

        return array_map(static function (array $row): DocumentForeignOperationDTO {
            $nature = PlNature::from($row['bucket']);

            return new DocumentForeignOperationDTO(
                $row['currency'],
                $row['paidOn'],
                $nature,
                DocumentPlContribution::contribution(1 === (int) $row['marketplace'] ? DocumentType::MARKETPLACE_PL : DocumentType::OTHER, $nature, $row['amount'], 1 === (int) $row['refund']),
            );
        }, $rows);
    }

    /**
     * Документы компании под фильтрами списка. Условия на операции — через EXISTS, а не
     * через WHERE по присоединённым операциям: список присоединяет их fetch-join'ом, и
     * WHERE по ним гидрировал бы документ с неполным набором операций — суммы строки и
     * итога врали бы.
     */
    private function createFilteredQueryBuilder(string $companyId, DocumentListDTO $dto): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('d')
            // Справочники — только своей компании: FK компанию не несут, и испорченная ссылка на
            // чужого контрагента, статью или проект показала бы чужое название и искалась бы по нему.
            ->leftJoin('d.counterparty', 'cp', Join::WITH, 'IDENTITY(cp.company) = :companyId')
            // Валюта документа — валюта его основания ДДС: нужна строкам списка и итогу.
            ->leftJoin('d.cashTransaction', 'ct', Join::WITH, 'IDENTITY(ct.company) = :companyId')
            ->andWhere('IDENTITY(d.company) = :companyId')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('companyId', $companyId);

        if (null !== $dto->dateFrom) {
            $queryBuilder->andWhere('d.date >= :dateFrom')
                ->setParameter('dateFrom', $dto->dateFrom);
        }

        if (null !== $dto->dateTo) {
            $queryBuilder->andWhere('d.date <= :dateTo')
                ->setParameter('dateTo', $dto->dateTo);
        }

        if (null !== $dto->type) {
            $queryBuilder->andWhere('d.type = :type')
                ->setParameter('type', $dto->type);
        }

        if (null !== $dto->status) {
            $queryBuilder->andWhere('d.status = :status')
                ->setParameter('status', $dto->status);
        }

        if (null !== $dto->number) {
            $queryBuilder->andWhere('LOWER(d.number) LIKE :number')
                ->setParameter('number', self::containsPattern($dto->number));
        }

        if (null !== $dto->counterpartyId) {
            $queryBuilder->andWhere('IDENTITY(d.counterparty) = :counterpartyId')
                ->setParameter('counterpartyId', $dto->counterpartyId);
        }

        if (null !== $dto->q) {
            $queryBuilder->andWhere($queryBuilder->expr()->orX(
                'LOWER(d.description) LIKE :q',
                'LOWER(d.number) LIKE :q',
                'LOWER(cp.name) LIKE :q',
                sprintf(
                    'EXISTS (SELECT qOp.id FROM %s qOp JOIN qOp.category qCategory WHERE qOp.document = d AND IDENTITY(qCategory.company) = :companyId AND LOWER(qCategory.name) LIKE :q)',
                    DocumentOperation::class,
                ),
            ))->setParameter('q', self::containsPattern($dto->q));
        }

        if (null !== $dto->projectDirectionId) {
            $queryBuilder->andWhere($queryBuilder->expr()->orX(
                'IDENTITY(d.projectDirection) = :projectDirectionId',
                sprintf(
                    'EXISTS (SELECT pOp.id FROM %s pOp WHERE pOp.document = d AND IDENTITY(pOp.projectDirection) = :projectDirectionId)',
                    DocumentOperation::class,
                ),
            ))->setParameter('projectDirectionId', $dto->projectDirectionId);
        }

        if (null !== $dto->responsibilityCenterId) {
            $queryBuilder->andWhere($queryBuilder->expr()->orX(
                'd.responsibilityCenterId = :responsibilityCenterId',
                sprintf(
                    'EXISTS (SELECT rOp.id FROM %s rOp WHERE rOp.document = d AND rOp.responsibilityCenterId = :responsibilityCenterId)',
                    DocumentOperation::class,
                ),
            ))->setParameter('responsibilityCenterId', $dto->responsibilityCenterId);
        }

        // Направление, статья и сумма — условия на одну и ту же операцию: «документ с доходной
        // операцией по статье X на сумму от N», а не три разных операции.
        $operationConditions = [];
        if (null !== $dto->direction) {
            // Природа операции, как в итоге и на вкладке «Операции»: у статьи без потока — знак суммы.
            $operationConditions[] = sprintf(
                '(fCategory.flow = :direction OR (fCategory.flow = :directionNone AND fOp.amount %s 0))',
                PLFlow::INCOME === $dto->direction ? '>' : '<',
            );
            $queryBuilder->setParameter('direction', $dto->direction)->setParameter('directionNone', PLFlow::NONE);
        }
        if (null !== $dto->categoryId) {
            $operationConditions[] = 'fCategory.id IN (:categoryIds)';
            $queryBuilder->setParameter('categoryIds', $this->categoryIds($companyId, $dto));
        }
        if (null !== $dto->amountFrom) {
            $operationConditions[] = 'ABS(fOp.amount) >= :amountFrom';
            $queryBuilder->setParameter('amountFrom', $dto->amountFrom);
        }
        if (null !== $dto->amountTo) {
            $operationConditions[] = 'ABS(fOp.amount) <= :amountTo';
            $queryBuilder->setParameter('amountTo', $dto->amountTo);
        }
        if ([] !== $operationConditions) {
            $queryBuilder->andWhere(sprintf(
                'EXISTS (SELECT fOp.id FROM %s fOp LEFT JOIN fOp.category fCategory WITH IDENTITY(fCategory.company) = :companyId WHERE fOp.document = d AND %s)',
                DocumentOperation::class,
                implode(' AND ', $operationConditions),
            ));
        }

        return $queryBuilder;
    }

    /**
     * Шаблон подстроки для LIKE: спецсимволы LIKE экранируются, иначе «%» из
     * пользовательского ввода превращает фильтр в «показать всё».
     */
    private static function containsPattern(string $value): string
    {
        return '%'.addcslashes(mb_strtolower($value), '%_\\').'%';
    }

    /** Returns active and soft-deleted documents so restore can use the same tenant-safe lookup. */
    public function findByIdAndCompany(string $id, string $companyId): ?Document
    {
        return $this->createQueryBuilder('d')
            ->andWhere('d.id = :id')
            ->andWhere('IDENTITY(d.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param string|null $categoryId только документы с операцией на эту статью ОПиУ
     *
     * @return Pagerfanta<Document>
     */
    public function paginateDeletedByCompany(string $companyId, int $page, int $perPage, ?string $categoryId = null): Pagerfanta
    {
        $perPage = max(1, min(200, $perPage));

        // Шаблон «Удалённых» считает доход и расход по операциям каждого документа:
        // без fetch-join каждая строка добавляла свои запросы.
        $queryBuilder = $this->createQueryBuilder('d')
            ->addSelect('pd', 'cp', 'op', 'opCategory', 'ct', 'opProject', 'opCounterparty')
            ->leftJoin('d.cashTransaction', 'ct', Join::WITH, 'IDENTITY(ct.company) = :companyId')
            ->leftJoin('d.projectDirection', 'pd', Join::WITH, 'IDENTITY(pd.company) = :companyId')
            ->leftJoin('d.counterparty', 'cp', Join::WITH, 'IDENTITY(cp.company) = :companyId')
            ->leftJoin('d.operations', 'op')
            ->leftJoin('op.category', 'opCategory', Join::WITH, 'IDENTITY(opCategory.company) = :companyId')
            ->leftJoin('op.projectDirection', 'opProject', Join::WITH, 'IDENTITY(opProject.company) = :companyId')
            ->leftJoin('op.counterparty', 'opCounterparty', Join::WITH, 'IDENTITY(opCounterparty.company) = :companyId')
            ->andWhere('IDENTITY(d.company) = :companyId')
            ->andWhere('d.deletedAt IS NOT NULL')
            ->setParameter('companyId', $companyId)
            ->orderBy('d.deletedAt', \SortDirection::Descending)
            ->addOrderBy('d.id', \SortDirection::Ascending);

        // Через EXISTS, а не условие на op: fetch-join гидрировал бы документ без прочих операций.
        if (null !== $categoryId) {
            $queryBuilder
                ->andWhere(sprintf('EXISTS (SELECT 1 FROM %s byCategory JOIN byCategory.category selectedCategory WHERE byCategory.document = d AND IDENTITY(byCategory.category) = :categoryId AND IDENTITY(selectedCategory.company) = :companyId)', DocumentOperation::class))
                ->setParameter('categoryId', $categoryId);
        }

        $pager = new Pagerfanta(new QueryAdapter($queryBuilder));
        $pager->setMaxPerPage($perPage);
        $pager->setAllowOutOfRangePages(true);
        $pager->setCurrentPage(max(1, $page));

        return $pager;
    }

    /**
     * Сохранённое состояние полей документа, которые меняет ручная правка: строка документа
     * под `FOR UPDATE` и его операции. Правка из формы сверяет с ним то, что загрузила форма, —
     * параллельная правка того же документа не перезаписывается молча.
     *
     * @return array{
     *     date: string,
     *     status: string,
     *     type: string,
     *     deleted: bool,
     *     projectDirectionId: ?string,
     *     responsibilityCenterId: ?string,
     *     number: ?string,
     *     description: ?string,
     *     counterpartyId: ?string,
     *     operations: array<string, array{amount: string, categoryId: ?string, projectDirectionId: ?string, responsibilityCenterId: ?string, comment: ?string}>
     * }|null
     */
    public function lockStoredState(string $documentId, string $companyId): ?array
    {
        $connection = $this->getEntityManager()->getConnection();
        $row = $connection->fetchAssociative(
            'SELECT date, status, type, deleted_at, project_direction_id, responsibility_center_id, number, description, counterparty_id FROM documents WHERE id = :id AND company_id = :company_id FOR UPDATE',
            ['id' => $documentId, 'company_id' => $companyId],
        );
        if (false === $row) {
            return null;
        }

        $operations = [];
        foreach ($connection->fetchAllAssociative(
            'SELECT id, amount, category_id, project_direction_id, responsibility_center_id, comment FROM document_operations WHERE document_id = :id',
            ['id' => $documentId],
        ) as $operation) {
            $operations[(string) $operation['id']] = [
                'amount' => (string) $operation['amount'],
                'categoryId' => null !== $operation['category_id'] ? (string) $operation['category_id'] : null,
                'projectDirectionId' => null !== $operation['project_direction_id'] ? (string) $operation['project_direction_id'] : null,
                'responsibilityCenterId' => null !== $operation['responsibility_center_id'] ? (string) $operation['responsibility_center_id'] : null,
                'comment' => null !== $operation['comment'] ? (string) $operation['comment'] : null,
            ];
        }

        return [
            'date' => (string) $row['date'],
            'status' => (string) $row['status'],
            'type' => (string) $row['type'],
            'deleted' => null !== $row['deleted_at'],
            'projectDirectionId' => null !== $row['project_direction_id'] ? (string) $row['project_direction_id'] : null,
            'responsibilityCenterId' => null !== $row['responsibility_center_id'] ? (string) $row['responsibility_center_id'] : null,
            'number' => null !== $row['number'] ? (string) $row['number'] : null,
            'description' => null !== $row['description'] ? (string) $row['description'] : null,
            'counterpartyId' => null !== $row['counterparty_id'] ? (string) $row['counterparty_id'] : null,
            'operations' => $operations,
        ];
    }

    /**
     * Дни, в которых регистр ОПиУ считает документы этих статей: активные и неудалённые.
     *
     * @param list<string> $categoryIds
     *
     * @return array<string, string> день (Y-m-d) → название одной из статей, по возрастанию дня
     */
    public function findRegisterDaysByCategories(string $companyId, array $categoryIds): array
    {
        /** @var list<array{date: \DateTimeImmutable, name: string}> $rows */
        $rows = $this->createQueryBuilder('d')
            ->select('DISTINCT d.date AS date, c.name AS name')
            ->join('d.operations', 'o')
            ->join('o.category', 'c')
            ->where('d.company = :company')
            ->andWhere('c.id IN (:categories)')
            ->andWhere('d.status = :status')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('company', $companyId)
            ->setParameter('categories', $categoryIds)
            ->setParameter('status', DocumentStatus::ACTIVE)
            ->orderBy('d.date', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $days = [];
        foreach ($rows as $row) {
            $days[$row['date']->format('Y-m-d')] ??= $row['name'];
        }

        return $days;
    }

    /**
     * Статьи фильтра: выбранная или, с «включая вложенные», она и потомки — только своей компании.
     *
     * @return list<string>
     */
    private function categoryIds(string $companyId, DocumentListDTO $dto): array
    {
        $id = (string) $dto->categoryId;
        if (!$dto->includeChildren) {
            return [$id];
        }

        return $this->getEntityManager()->getRepository(PLCategory::class)->findSubtreeIds($companyId, $id) ?: [$id];
    }
}
