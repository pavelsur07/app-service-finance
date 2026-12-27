<?php

declare(strict_types=1);

namespace App\Finance\Repository;

use App\Cash\Enum\FiatCurrency;
use App\Finance\Application\Service\DocumentPlContribution;
use App\Finance\DTO\DocumentForeignOperationDTO;
use App\Finance\DTO\DocumentListDTO;
use App\Finance\DTO\DocumentListTotalsDTO;
use App\Finance\Entity\DocumentOperation;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\DocumentStatus;
use App\Finance\Enum\DocumentType;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PlNature;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query\Expr\Join;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;

class DocumentOperationRepository extends ServiceEntityRepository
{
    /** Природа операции, как у регистра ОПиУ: flow статьи, у статьи без потока — знак суммы. */
    private const IS_INCOME = '(category.flow = :income OR (category.flow = :none AND op.amount > 0))';
    private const IS_EXPENSE = '(category.flow = :expense OR (category.flow = :none AND op.amount < 0))';
    /** Возврат, как DocumentPlContribution::isRefund(): деньги пришли по расходной статье или ушли по доходной. */
    private const IS_REFUND = "((d.type = 'DEAL_SALE' AND d.source = 'deals' AND op.amount < 0) OR (op.amount > 0 AND ((ct.direction = 'INFLOW' AND category.flow = :expense) OR (ct.direction = 'OUTFLOW' AND category.flow = :income))))";

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentOperation::class);
    }

    /**
     * Вкладка «Операции»: одна строка — одна операция неудалённого документа компании.
     *
     * Присоединяются только связи «к одному»: документ и его контрагент, проект и основание,
     * статья, проект и контрагент операции. Коллекцию `d.operations` присоединять нельзя:
     * под фильтром по операциям документ гидрировался бы с неполным набором операций.
     *
     * @return Pagerfanta<DocumentOperation>
     */
    public function paginateForList(string $companyId, DocumentListDTO $dto): Pagerfanta
    {
        $allowedLimits = [20, 30, 50];
        $limit = in_array($dto->limit, $allowedLimits, true) ? $dto->limit : $allowedLimits[0];

        $queryBuilder = $this->createFilteredQueryBuilder($companyId, $dto)
            ->addSelect('d', 'category', 'opCp', 'dCp', 'ct', 'opPd', 'dPd')
            ->orderBy('d.date', \SortDirection::Descending)
            // Без id документа и операции порядок при равных датах не определён, и строка
            // могла бы попасть на две страницы.
            ->addOrderBy('d.id', \SortDirection::Ascending)
            ->addOrderBy('op.id', \SortDirection::Ascending);

        // Коллекций в выборке нет — подзапрос по различным id для пагинации не нужен.
        $pager = new Pagerfanta(new QueryAdapter($queryBuilder, false));
        $pager->setMaxPerPage($limit);
        $pager->setCurrentPage(max(1, $dto->page));

        return $pager;
    }

    /**
     * Итог вкладки «Операции» по всей выборке фильтра: число операций и их документов,
     * доход, расход и результат по валютам. Правила — как у вкладки документов
     * (DocumentRepository::summarizeByCompany), но в итог входят только найденные операции;
     * у marketplace_pl — значение для отчёта: в доход amount, в расход −amount.
     */
    public function summarizeForList(string $companyId, DocumentListDTO $dto): DocumentListTotalsDTO
    {
        /** @var list<array{currency: string, documents: int|string, operations: int|string, incomeTotal: string|null, expenseTotal: string|null}> $plain */
        $plain = $this->withNatureParameters($this->createFilteredQueryBuilder($companyId, $dto))
            ->select("COALESCE(ct.currency, 'RUB') AS currency")
            ->addSelect('COUNT(DISTINCT d.id) AS documents')
            ->addSelect('COUNT(op.id) AS operations')
            ->addSelect(sprintf('SUM(CASE WHEN d.type <> :marketplace AND %s THEN (CASE WHEN %s THEN -ABS(op.amount) ELSE ABS(op.amount) END) ELSE 0 END) AS incomeTotal', self::IS_INCOME, self::IS_REFUND))
            ->addSelect(sprintf('SUM(CASE WHEN d.type <> :marketplace AND %s THEN (CASE WHEN %s THEN -ABS(op.amount) ELSE ABS(op.amount) END) ELSE 0 END) AS expenseTotal', self::IS_EXPENSE, self::IS_REFUND))
            ->groupBy('currency')
            ->setParameter('marketplace', DocumentType::MARKETPLACE_PL)
            ->getQuery()
            ->getScalarResult();

        /** @var list<array{currency: string, bucket: string, signedTotal: string}> $found */
        $found = $this->marketplaceBuckets($companyId, $dto)
            ->addSelect("COALESCE(ct.currency, 'RUB') AS currency")
            ->addGroupBy('currency')
            ->getQuery()
            ->getScalarResult();

        $marketplace = array_map(static fn (array $row): array => [
            'currency' => $row['currency'],
            'bucket' => $row['bucket'],
            'amount' => DocumentPlContribution::contribution(DocumentType::MARKETPLACE_PL, PlNature::from($row['bucket']), (string) $row['signedTotal']),
        ], $found);

        return DocumentListTotalsDTO::fromAggregates($plain, $marketplace);
    }

    /**
     * Операции выборки с основанием в иностранной валюте — для пересчёта рублёвого итога по курсу
     * на дату оплаты. Отбор и природа — как у summarizeForList().
     * ponytail: по строке на операцию; станет тысячи валютных операций — группировать по валюте и дате.
     *
     * @return list<DocumentForeignOperationDTO>
     */
    public function listForeignOperations(string $companyId, DocumentListDTO $dto): array
    {
        /** @var list<array{currency: string, paidOn: \DateTimeImmutable, amount: string, bucket: string, marketplace: int|string, refund: int|string}> $rows */
        $rows = $this->withNatureParameters($this->createFilteredQueryBuilder($companyId, $dto))
            ->select('ct.currency AS currency', 'ct.occurredAt AS paidOn', 'op.amount AS amount')
            ->addSelect(sprintf("CASE WHEN %s THEN 'INCOME' ELSE 'EXPENSE' END AS bucket", self::IS_INCOME))
            ->addSelect('CASE WHEN d.type = :marketplace THEN 1 ELSE 0 END AS marketplace')
            ->addSelect(sprintf('CASE WHEN %s THEN 1 ELSE 0 END AS refund', self::IS_REFUND))
            ->andWhere('ct.currency <> :rub')
            ->andWhere(sprintf('(%s OR %s)', self::IS_INCOME, self::IS_EXPENSE))
            ->setParameter('rub', FiatCurrency::RUB->value)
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
     * Сколько всего операций в каждом документе страницы — без фильтров списка.
     *
     * @param list<string> $documentIds
     *
     * @return array<string, int>
     */
    public function countByDocuments(string $companyId, array $documentIds): array
    {
        if ([] === $documentIds) {
            return [];
        }

        /** @var list<array{documentId: string, operations: int|string}> $rows */
        $rows = $this->createQueryBuilder('op')
            ->select('d.id AS documentId')
            ->addSelect('COUNT(op.id) AS operations')
            ->innerJoin('op.document', 'd')
            ->andWhere('IDENTITY(d.company) = :companyId')
            ->andWhere('d.id IN (:documentIds)')
            ->setParameter('companyId', $companyId)
            ->setParameter('documentIds', $documentIds)
            ->groupBy('d.id')
            ->getQuery()
            ->getScalarResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row['documentId']] = (int) $row['operations'];
        }

        return $counts;
    }

    /**
     * Найденные операции marketplace_pl со статьёй и природой, сгруппированные по документу,
     * статье и природе; вызывающий добавляет свои колонки разреза.
     */
    private function marketplaceBuckets(string $companyId, DocumentListDTO $dto): QueryBuilder
    {
        return $this->withNatureParameters($this->createFilteredQueryBuilder($companyId, $dto))
            ->select(sprintf("CASE WHEN %s THEN 'INCOME' ELSE 'EXPENSE' END AS bucket", self::IS_INCOME))
            ->addSelect('SUM(op.amount) AS signedTotal')
            ->andWhere('d.type = :marketplace')
            ->andWhere(sprintf('(%s OR %s)', self::IS_INCOME, self::IS_EXPENSE))
            ->groupBy('bucket')
            ->setParameter('marketplace', DocumentType::MARKETPLACE_PL);
    }

    private function withNatureParameters(QueryBuilder $queryBuilder): QueryBuilder
    {
        return $queryBuilder
            ->setParameter('income', PLFlow::INCOME)
            ->setParameter('expense', PLFlow::EXPENSE)
            ->setParameter('none', PLFlow::NONE);
    }

    /**
     * Операции неудалённых документов компании под фильтрами списка. Проект, ЦФО и
     * контрагент — значения операции, а если их нет, то документа: так строку видит
     * пользователь и так её разносит регистр ОПиУ.
     */
    private function createFilteredQueryBuilder(string $companyId, DocumentListDTO $dto): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('op')
            ->innerJoin('op.document', 'd')
            // Справочники — только своей компании: FK компанию не несут, и испорченная ссылка на
            // чужую статью, контрагента или проект показала бы чужое название и искалась бы по нему.
            // Такая связь гидрируется как пустая (как в JSON-выгрузке ОПиУ).
            ->leftJoin('op.category', 'category', Join::WITH, 'IDENTITY(category.company) = :companyId')
            ->leftJoin('op.counterparty', 'opCp', Join::WITH, 'IDENTITY(opCp.company) = :companyId')
            ->leftJoin('d.counterparty', 'dCp', Join::WITH, 'IDENTITY(dCp.company) = :companyId')
            ->leftJoin('op.projectDirection', 'opPd', Join::WITH, 'IDENTITY(opPd.company) = :companyId')
            ->leftJoin('d.projectDirection', 'dPd', Join::WITH, 'IDENTITY(dPd.company) = :companyId')
            // Валюта операции — валюта основания ДДС её документа, без основания — рубли.
            ->leftJoin('d.cashTransaction', 'ct', Join::WITH, 'IDENTITY(ct.company) = :companyId')
            ->andWhere('IDENTITY(d.company) = :companyId')
            ->andWhere('d.deletedAt IS NULL')
            ->setParameter('companyId', $companyId);

        if (null !== $dto->dateFrom) {
            $queryBuilder->andWhere('d.date >= :dateFrom')->setParameter('dateFrom', $dto->dateFrom);
        }

        if (null !== $dto->dateTo) {
            $queryBuilder->andWhere('d.date <= :dateTo')->setParameter('dateTo', $dto->dateTo);
        }

        if (null !== $dto->type) {
            $queryBuilder->andWhere('d.type = :type')->setParameter('type', $dto->type);
        }

        if (null !== $dto->status) {
            $queryBuilder->andWhere('d.status = :status')->setParameter('status', $dto->status);
        }

        if (null !== $dto->number) {
            $queryBuilder->andWhere('LOWER(d.number) LIKE :number')
                ->setParameter('number', self::containsPattern($dto->number));
        }

        // Как на вкладке документов — по шапке: все операции документа выбранного контрагента.
        if (null !== $dto->counterpartyId) {
            $queryBuilder->andWhere('IDENTITY(d.counterparty) = :counterpartyId')
                ->setParameter('counterpartyId', $dto->counterpartyId);
        }

        if (null !== $dto->q) {
            $queryBuilder->andWhere($queryBuilder->expr()->orX(
                'LOWER(d.description) LIKE :q',
                'LOWER(d.number) LIKE :q',
                'LOWER(COALESCE(opCp.name, dCp.name)) LIKE :q',
                'LOWER(category.name) LIKE :q',
                'LOWER(op.comment) LIKE :q',
            ))->setParameter('q', self::containsPattern($dto->q));
        }

        if (null !== $dto->projectDirectionId) {
            $queryBuilder->andWhere('COALESCE(opPd.id, dPd.id) = :projectDirectionId')
                ->setParameter('projectDirectionId', $dto->projectDirectionId);
        }

        if (null !== $dto->responsibilityCenterId) {
            $queryBuilder->andWhere('COALESCE(op.responsibilityCenterId, d.responsibilityCenterId) = :responsibilityCenterId')
                ->setParameter('responsibilityCenterId', $dto->responsibilityCenterId);
        }

        if (null !== $dto->direction) {
            // Только параметры условия: лишний параметр Doctrine считает ошибкой запроса.
            $isIncome = PLFlow::INCOME === $dto->direction;
            $queryBuilder->andWhere($isIncome ? self::IS_INCOME : self::IS_EXPENSE)
                ->setParameter($isIncome ? 'income' : 'expense', $dto->direction)
                ->setParameter('none', PLFlow::NONE);
        }

        if (null !== $dto->categoryId) {
            $queryBuilder->andWhere('category.id IN (:categoryIds)')->setParameter('categoryIds', $this->categoryIds($companyId, $dto));
        }

        if (null !== $dto->amountFrom) {
            $queryBuilder->andWhere('ABS(op.amount) >= :amountFrom')->setParameter('amountFrom', $dto->amountFrom);
        }

        if (null !== $dto->amountTo) {
            $queryBuilder->andWhere('ABS(op.amount) <= :amountTo')->setParameter('amountTo', $dto->amountTo);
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

    /**
     * Операции, которые журнал по статье покажет, а отчёт ОПиУ не посчитает: без проекта ни в строке, ни в шапке
     * (`PLRegisterUpdater` их пропускает) или на статье не типа «ввод» (группа складывает только вложенные,
     * KPI — формула). Проведённые неудалённые документы за период, как у регистра; повторы схлопнуты.
     *
     * @return list<array{date: string, categoryId: string, projectId: string|null, centerId: string|null}>
     */
    public function findOutsidePlReport(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        /** @var list<array{date: \DateTimeInterface, categoryId: string, projectId: string|null, centerId: string|null}> $rows */
        $rows = $this->createQueryBuilder('op')
            ->select(
                'DISTINCT d.date AS date',
                'category.id AS categoryId',
                'COALESCE(IDENTITY(op.projectDirection), IDENTITY(d.projectDirection)) AS projectId',
                'COALESCE(op.responsibilityCenterId, d.responsibilityCenterId) AS centerId',
            )
            ->innerJoin('op.document', 'd')
            ->innerJoin('op.category', 'category', Join::WITH, 'IDENTITY(category.company) = :companyId')
            ->andWhere('IDENTITY(d.company) = :companyId')
            ->andWhere('d.deletedAt IS NULL')
            ->andWhere('d.status = :active')
            ->andWhere('d.date BETWEEN :from AND :to')
            ->andWhere('((op.projectDirection IS NULL AND d.projectDirection IS NULL) OR category.type <> :leaf)')
            ->setParameter('companyId', $companyId)
            ->setParameter('active', DocumentStatus::ACTIVE)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59))
            ->setParameter('leaf', PLCategoryType::LEAF_INPUT)
            ->getQuery()
            ->getArrayResult();

        return array_values(array_unique(array_map(static fn (array $row): array => [
            'date' => $row['date']->format('Y-m-d'),
            'categoryId' => (string) $row['categoryId'],
            'projectId' => $row['projectId'],
            'centerId' => $row['centerId'],
        ], $rows), \SORT_REGULAR));
    }
}
