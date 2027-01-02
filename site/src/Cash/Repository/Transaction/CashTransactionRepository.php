<?php

declare(strict_types=1);

namespace App\Cash\Repository\Transaction;

use App\Cash\Application\DTO\CashTransactionFilters;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Company\Entity\Company;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Webmozart\Assert\Assert;

/**
 * @phpstan-type ImportSnapshot array{id: string, date: string, amount: string, direction: string, currency: string, docNumber: ?string, description: ?string, counterparty: ?string, occurredAt: string, counterpartyId: ?string, importSource: ?string}
 */
class CashTransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CashTransaction::class);
    }

    /** @param list<string> $externalIds
     * @return list<string>
     */
    public function lockSettlementSourcesForAccount(string $companyId, string $accountId, array $externalIds): array
    {
        $db = $this->getEntityManager()->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('Account source locks require a transaction.');
        }

        if ([] === $externalIds) {
            return [];
        }

        return array_map(static fn ($id): string => (string) $id, $db->fetchFirstColumn('SELECT id FROM cash_transaction WHERE company_id = :company AND money_account_id = :account AND external_id IN (:externalIds) AND deleted_at IS NULL ORDER BY id FOR UPDATE', ['company' => $companyId, 'account' => $accountId, 'externalIds' => $externalIds], ['externalIds' => ArrayParameterType::STRING]));
    }

    public function getSettlementSourceForUpdate(string $companyId, string $transactionId): \App\Cash\Application\DTO\CashSettlementSource
    {
        $db = $this->getEntityManager()->getConnection();
        if (!$db->isTransactionActive()) {
            throw new \LogicException('Snapshot requires a transaction.');
        }
        $row = $db->fetchAssociative('SELECT id, company_id, counterparty_id, amount, currency, occurred_at, direction, deleted_at, is_transfer, money_account_id FROM cash_transaction WHERE company_id = :company AND id = :id FOR UPDATE', ['company' => $companyId, 'id' => $transactionId]);
        if (false === $row) {
            throw new \DomainException('Транзакция ДДС не найдена.');
        }
        $money = \App\Shared\Domain\ValueObject\Money::fromString((string) $row['amount'], (string) $row['currency']);

        return new \App\Cash\Application\DTO\CashSettlementSource((string) $row['id'], $companyId, null === $row['counterparty_id'] ? null : (string) $row['counterparty_id'], $money, new \DateTimeImmutable((string) $row['occurred_at']), CashDirection::from((string) $row['direction']), null !== $row['deleted_at'], (bool) $row['is_transfer'], hash('sha256', json_encode($row, \JSON_THROW_ON_ERROR)));
    }

    /** @return list<ImportSnapshot> */
    public function findImportCandidates(string $companyId, string $accountId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        // Scalar projection deliberately bypasses the ORM identity map: a preview
        // must not retain every transaction in the statement's date range.
        /** @var list<ImportSnapshot> $rows */
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT t.id, t.occurred_at::text AS date, t.amount::text AS amount,
                    t.direction, t.currency, t.doc_number AS "docNumber", t.description,
                    c.name AS counterparty, t.occurred_at::text AS "occurredAt",
                    t.counterparty_id AS "counterpartyId", t.import_source AS "importSource"
             FROM cash_transaction t
             LEFT JOIN counterparty c ON c.id = t.counterparty_id AND c.company_id = t.company_id
             WHERE t.company_id = :company AND t.money_account_id = :account
               AND t.deleted_at IS NULL AND t.occurred_at >= :from AND t.occurred_at < :to
             ORDER BY t.id',
            ['company' => $companyId, 'account' => $accountId, 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        );

        return $rows;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<CashTransaction>
     */
    public function findForDescriptionUpdate(string $companyId, string $accountId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $connection = $this->getEntityManager()->getConnection();
        if (!$connection->isTransactionActive()) {
            throw \Doctrine\ORM\TransactionRequiredException::transactionRequired();
        }
        // PostgreSQL cannot lock the nullable side of a LEFT JOIN. Lock only
        // scoped parent rows first, then hydrate their counterparties in one query
        // while the parent locks remain held until the caller commits the chunk.
        /** @var list<string> $lockedIds */
        $lockedIds = $connection->fetchFirstColumn(
            'SELECT id FROM cash_transaction
             WHERE company_id = :company AND money_account_id = :account AND id IN (:ids)
             ORDER BY id FOR UPDATE',
            ['company' => $companyId, 'account' => $accountId, 'ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
        if ([] === $lockedIds) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->leftJoin('t.counterparty', 'c', 'WITH', 'IDENTITY(c.company) = :company')->addSelect('c')
            ->andWhere('IDENTITY(t.company) = :company')->setParameter('company', $companyId)
            ->andWhere('IDENTITY(t.moneyAccount) = :account')->setParameter('account', $accountId)
            ->andWhere('t.id IN (:ids)')->setParameter('ids', $lockedIds)
            ->orderBy('t.id', \SortDirection::Ascending)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function findOneByIdAndCompanyId(string $id, string $companyId): ?CashTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.id = :id')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Загружает транзакцию под PESSIMISTIC_WRITE: параллельное применение автоправил (ручное и из воркера)
     * по одной транзакции выстраивается в очередь, и второй видит строки разбивки, уже записанные первым.
     * Без блокировки оба читают транзакцию без строк и вставляют одну и ту же пару (транзакция, категория) —
     * нарушение uniq_cts_tx_category (GlitchTip #414).
     *
     * Вызывать внутри транзакции и до первого чтения этой транзакции в текущем EntityManager:
     * уже загруженная сущность (и её коллекции строк и документов) не обновляется —
     * вызывающий сначала делает clear() (см. CreateDocumentFromTransactionAction).
     */
    public function findOneByIdAndCompanyIdForUpdate(string $id, string $companyId): ?CashTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.id = :id')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->setParameter('id', $id)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();
    }

    /**
     * Активные операции компании с заполненным контрагентом: только поля для отбора, без сущностей.
     *
     * @return list<array{id: string, occurredAt: \DateTimeImmutable, amount: string, description: ?string, counterpartyName: string}>
     */
    public function findActiveWithCounterparty(string $companyId): array
    {
        /** @var list<array{id: string, occurredAt: \DateTimeImmutable, amount: string, description: ?string, counterpartyName: string}> $rows */
        $rows = $this->createQueryBuilder('t')
            ->select('t.id AS id', 't.occurredAt AS occurredAt', 't.amount AS amount', 't.description AS description', 'party.name AS counterpartyName')
            ->innerJoin('t.counterparty', 'party')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('companyId', $companyId)
            ->orderBy('t.occurredAt', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        return $rows;
    }

    /**
     * @param list<string> $ids
     *
     * @return list<CashTransaction>
     */
    public function findActiveByIdsAndCompanyId(array $ids, string $companyId): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->addSelect('moneyAccount')
            ->innerJoin('t.moneyAccount', 'moneyAccount')
            ->andWhere('t.id IN (:ids)')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('ids', $ids)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param list<string> $transactionIds
     */
    public function hasAnyTransferAggregateByIdsAndCompanyId(array $transactionIds, string $companyId): bool
    {
        if ([] === $transactionIds) {
            return false;
        }

        return (bool) $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT EXISTS ('
            .' SELECT 1 FROM cash_transfer transfer'
            .' INNER JOIN cash_transaction transaction'
            .' ON (transaction.id = transfer.source_transaction_id OR transaction.id = transfer.target_transaction_id)'
            .' WHERE transfer.company_id = :companyId'
            .' AND transaction.company_id = :companyId'
            .' AND transaction.id IN (:transactionIds)'
            .')',
            ['companyId' => $companyId, 'transactionIds' => $transactionIds],
            ['transactionIds' => ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $accountIds
     *
     * @return iterable<CashTransaction>
     */
    public function iterateForAutoRulePreview(
        Company $company,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array $accountIds = [],
    ): iterable {
        $em = $this->getEntityManager();
        // Предпросмотр читает всю историю периода. Своя identity map позволяет освобождать
        // операции и их связи порциями, сохраняя управляемые объекты формы и текущих правил.
        $reader = new EntityManager($em->getConnection(), $em->getConfiguration());
        $params = ['company' => $company->getId(), 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
        $cursor = '';
        $accountFilter = '';
        $types = [];
        if ([] !== $accountIds) {
            $accountFilter = ' AND money_account_id IN (:accounts)';
            $params['accounts'] = $accountIds;
            $types['accounts'] = ArrayParameterType::STRING;
        }
        do {
            $page = $reader->getConnection()->fetchAllAssociative(
                'SELECT occurred_at, id FROM cash_transaction WHERE company_id = :company AND deleted_at IS NULL
                 AND NOT EXISTS (SELECT 1 FROM cash_transfer tr WHERE tr.company_id = :company
                     AND cash_transaction.id IN (tr.source_transaction_id, tr.target_transaction_id))
                 AND occurred_at BETWEEN :from AND :to '.$accountFilter.' '.$cursor.' ORDER BY occurred_at DESC, id DESC LIMIT 100',
                $params,
                $types,
            );
            if ([] === $page) {
                return;
            }

            $query = $reader->createQueryBuilder()
                ->select('t', 'account', 'party', 'category', 'project', 'split', 'company')
                ->from(CashTransaction::class, 't')
                ->innerJoin('t.company', 'company')
                ->innerJoin('t.moneyAccount', 'account')
                ->leftJoin('t.counterparty', 'party')
                ->leftJoin('t.cashflowCategory', 'category')
                ->leftJoin('t.projectDirection', 'project')
                ->leftJoin('t.splits', 'split')
                ->where('company.id = :company AND t.id IN (:ids) AND t.deletedAt IS NULL')
                ->setParameter('company', $company->getId())
                ->setParameter('ids', array_column($page, 'id'))
                ->orderBy('t.occurredAt', \SortDirection::Descending)
                ->addOrderBy('t.id', \SortDirection::Descending)
                ->getQuery();
            yield from $query->getResult();
            $reader->clear();
            $last = $page[array_key_last($page)];
            $params['lastDate'] = $last['occurred_at'];
            $params['lastId'] = $last['id'];
            $cursor = 'AND (occurred_at, id) < (:lastDate, :lastId)';
        } while (100 === count($page));
    }

    public function maxUpdatedAtForCompany(Company $company): ?\DateTimeImmutable
    {
        $maxUpdatedAt = $this->createQueryBuilder('t')
            ->select('MAX(t.updatedAt)')
            ->andWhere('t.company = :company')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->getQuery()
            ->getSingleScalarResult();

        if (!$maxUpdatedAt instanceof \DateTimeInterface) {
            return null;
        }

        return \DateTimeImmutable::createFromInterface($maxUpdatedAt);
    }

    /**
     * @return list<array{date:string,inflow:string,outflow:string}>
     */
    public function sumByDay(Company $company, MoneyAccount $account, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $qb = $this->createQueryBuilder('t')
            ->select(
                't.occurredAt as date',
                "SUM(CASE WHEN t.direction = 'INFLOW' THEN ABS(t.amount) ELSE 0 END) as inflow",
                "SUM(CASE WHEN t.direction = 'OUTFLOW' THEN ABS(t.amount) ELSE 0 END) as outflow"
            )
            ->where('t.company = :company')
            ->andWhere('t.moneyAccount = :account')
            ->andWhere('t.occurredAt BETWEEN :from AND :to')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('account', $account)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59))
            ->groupBy('date')
            ->orderBy('date', \SortDirection::Ascending);

        return $qb->getQuery()->getArrayResult();
    }

    public function findLatestOccurredAtForAccountFrom(
        Company $company,
        MoneyAccount $account,
        \DateTimeImmutable $from,
    ): ?\DateTimeImmutable {
        $value = $this->createQueryBuilder('t')
            ->select('MAX(t.occurredAt)')
            ->where('t.company = :company')
            ->andWhere('t.moneyAccount = :account')
            ->andWhere('t.occurredAt >= :from')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $company)
            ->setParameter('account', $account)
            ->setParameter('from', $from->setTime(0, 0))
            ->getQuery()
            ->getSingleScalarResult();

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value)->setTime(0, 0);
        }

        return \is_string($value) && '' !== $value
            ? (new \DateTimeImmutable($value))->setTime(0, 0)
            : null;
    }

    /**
     * Неудалённые транзакции компании с эвристическим dedupe_hash (дата, сумма, назначение),
     * разложенные по номеру документа (пустой номер — ''). Файловый импорт снимает это один раз
     * на хеш и расходует совпадения строками файла.
     *
     * @return array<string, int> номер документа → сколько транзакций
     */
    public function countActiveByCompanyDedupeGroupedByDocNumber(string $companyId, string $dedupeHash): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            <<<'SQL'
SELECT COALESCE(BTRIM(doc_number), '') AS doc_number, COUNT(*) AS n
FROM cash_transaction
WHERE company_id = :company_id
  AND dedupe_hash = :dedupe_hash
  AND deleted_at IS NULL
GROUP BY 1
SQL,
            ['company_id' => $companyId, 'dedupe_hash' => $dedupeHash],
        );

        $counts = [];
        foreach ($rows as $row) {
            $counts[(string) $row['doc_number']] = (int) $row['n'];
        }

        return $counts;
    }

    public function findOneByCompanyImportSourceExternalId(string $companyId, string $importSource, string $externalId): ?CashTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->andWhere('t.importSource = :importSource')
            ->andWhere('t.externalId = :externalId')
            ->andWhere('t.deletedAt IS NULL')
            ->setMaxResults(1)
            ->setParameter('companyId', $companyId)
            ->setParameter('importSource', $importSource)
            ->setParameter('externalId', $externalId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param list<string> $externalIds
     *
     * @return array<string,array<string,mixed>>
     */
    public function findStatementMovements(string $companyId, string $source, array $externalIds): array
    {
        if ([] === $externalIds) {
            return [];
        }

        return $this->getEntityManager()->getConnection()->fetchAllAssociativeIndexed(
            'SELECT external_id, money_account_id, occurred_at, direction, amount, currency, description, imported_description_overridden, deleted_at
             FROM cash_transaction WHERE company_id = :company AND import_source = :source AND external_id IN (:ids)',
            ['company' => $companyId, 'source' => $source, 'ids' => $externalIds],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<string> $moneyAccountIds
     *
     * @return array<string, string>
     */
    public function lastOperationDatesFromOtherSources(string $companyId, string $source, array $moneyAccountIds): array
    {
        if ([] === $moneyAccountIds) {
            return [];
        }

        return $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT money_account_id, MAX(occurred_at) FROM cash_transaction
             WHERE company_id = :company AND money_account_id IN (:accounts) AND occurred_at <= :today
                AND deleted_at IS NULL AND import_source IS DISTINCT FROM :source
             GROUP BY money_account_id',
            ['company' => $companyId, 'accounts' => $moneyAccountIds, 'today' => new \DateTimeImmutable('today')->format('Y-m-d'), 'source' => $source],
            ['accounts' => ArrayParameterType::STRING],
        );
    }

    /**
     * Какие из внешних идентификаторов источника уже загружены, включая удалённые
     * пользователем строки: уникальный индекс `uniq_cashflow_import` удалённые тоже держит.
     *
     * @param list<string> $externalIds
     *
     * @return list<string>
     */
    public function findImportedExternalIds(string $companyId, string $importSource, array $externalIds): array
    {
        Assert::uuid($companyId);
        if ([] === $externalIds) {
            return [];
        }

        $found = [];
        foreach (array_chunk(array_values(array_unique($externalIds)), 1000) as $chunk) {
            $rows = $this->createQueryBuilder('t')
                ->select('t.externalId')
                ->andWhere('IDENTITY(t.company) = :companyId')
                ->andWhere('t.importSource = :importSource')
                ->andWhere('t.externalId IN (:externalIds)')
                ->setParameter('companyId', $companyId)
                ->setParameter('importSource', $importSource)
                ->setParameter('externalIds', $chunk)
                ->getQuery()
                ->getSingleColumnResult();
            foreach ($rows as $externalId) {
                $found[] = (string) $externalId;
            }
        }

        return $found;
    }

    public function findAnyByCompanyImportSourceExternalId(string $companyId, string $importSource, string $externalId): ?CashTransaction
    {
        return $this->createQueryBuilder('t')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->andWhere('t.importSource = :importSource')
            ->andWhere('t.externalId = :externalId')
            ->setMaxResults(1)
            ->setParameter('companyId', $companyId)
            ->setParameter('importSource', $importSource)
            ->setParameter('externalId', $externalId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Диапазон дат операций счёта из источника импорта, созданных не раньше
     * $createdSince. Нужен, чтобы пересчитать остатки по пачкам, зафиксированным
     * до падения импорта.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    public function findOccurredRangeByCompanyAccountSourceCreatedSince(
        string $companyId,
        string $moneyAccountId,
        string $importSource,
        \DateTimeImmutable $createdSince,
    ): ?array {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT min(occurred_at) AS min_at, max(occurred_at) AS max_at FROM cash_transaction
             WHERE company_id = :companyId AND money_account_id = :accountId
               AND import_source = :importSource AND created_at >= :createdSince AND deleted_at IS NULL',
            [
                'companyId' => $companyId,
                'accountId' => $moneyAccountId,
                'importSource' => $importSource,
                'createdSince' => $createdSince->format('Y-m-d H:i:s'),
            ],
        );

        if (false === $row || null === $row['min_at'] || null === $row['max_at']) {
            return null;
        }

        return [new \DateTimeImmutable((string) $row['min_at']), new \DateTimeImmutable((string) $row['max_at'])];
    }

    public function findAnyIdByCompanyImportSourceExternalIdDbal(string $companyId, string $importSource, string $externalId): ?string
    {
        $id = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT id FROM cash_transaction WHERE company_id = :companyId AND import_source = :importSource AND external_id = :externalId LIMIT 1',
            [
                'companyId' => $companyId,
                'importSource' => $importSource,
                'externalId' => $externalId,
            ],
        );

        if (false === $id || null === $id) {
            return null;
        }

        return (string) $id;
    }

    public function findActiveByCompanyAccountExternalId(
        Company $company,
        MoneyAccount $account,
        string $externalId,
    ): ?CashTransaction {
        return $this->createQueryBuilder('t')
            ->where('t.company = :company')
            ->andWhere('t.moneyAccount = :account')
            ->andWhere('t.externalId = :externalId')
            ->andWhere('t.deletedAt IS NULL')
            ->setMaxResults(1)
            ->setParameter('company', $company)
            ->setParameter('account', $account)
            ->setParameter('externalId', $externalId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function paginateDeletedByCompany(string $companyId, int $page, int $perPage): Pagerfanta
    {
        // Счёт и контрагент видны в каждой строке. Пачка удаляется в одну секунду — порядок добирает id.
        $qb = $this->createQueryBuilder('t')
            ->addSelect('pageAccount', 'pageCounterparty')
            ->innerJoin('t.moneyAccount', 'pageAccount')
            ->leftJoin('t.counterparty', 'pageCounterparty')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->andWhere('t.deletedAt IS NOT NULL')
            ->setParameter('companyId', $companyId)
            ->orderBy('t.deletedAt', \SortDirection::Descending)
            ->addOrderBy('t.id', \SortDirection::Descending);

        $pager = new Pagerfanta(new QueryAdapter($qb, false, false));
        $pager->setMaxPerPage($perPage);
        $pager->setAllowOutOfRangePages(true);
        $pager->setCurrentPage($page);

        return $pager;
    }

    public function paginateByCompanyWithFilters(
        Company $company,
        array $filters,
        int $page,
        int $perPage,
    ): Pagerfanta {
        // Счёт, контрагент и проект показываются в каждой строке: to-one join не размножает
        // строки, поэтому LIMIT страницы по-прежнему режет транзакции, а запросов по строке нет.
        $qb = $this->createFilteredQueryBuilder($company, $filters)
            ->addSelect('pageAccount', 'pageCounterparty', 'pageProject')
            ->innerJoin('t.moneyAccount', 'pageAccount')
            ->leftJoin('t.counterparty', 'pageCounterparty')
            ->leftJoin('t.projectDirection', 'pageProject');
        $this->orderList($qb, $filters);
        $pager = new Pagerfanta(new QueryAdapter($qb, false, false));
        $pager->setMaxPerPage($perPage);
        $pager->setAllowOutOfRangePages(true);
        $pager->setCurrentPage($page);

        return $pager;
    }

    /**
     * Тот же набор фильтров, что и на экране, но без пагинации — для экспорта.
     *
     * Отдаём только нужные колонки: сущности не гидрируются, identity map не растёт,
     * поэтому память не зависит от размера выгрузки.
     *
     * @param array<string, string|null> $filters
     *
     * @return iterable<array{
     *     occurredAt: \DateTimeImmutable,
     *     direction: CashDirection,
     *     amount: string,
     *     accountName: string,
     *     categoryId: ?string,
     *     categoryName: ?string,
     *     description: ?string,
     *     counterpartyName: ?string
     * }>
     */
    public function iterateByCompanyWithFilters(Company $company, array $filters): iterable
    {
        $qb = $this->createFilteredQueryBuilder($company, $filters)
            ->select(
                't.occurredAt AS occurredAt',
                't.direction AS direction',
                // Решение D4: одна строка выгрузки на строку разбивки. Без COALESCE
                // транзакция без категории ушла бы в файл с пустой суммой.
                'COALESCE(split.amount, t.amount) AS amount',
                'moneyAccount.name AS accountName',
                'cashflowCategory.id AS categoryId',
                'cashflowCategory.name AS categoryName',
                't.description AS description',
                'counterparty.name AS counterpartyName',
            )
            ->innerJoin('t.moneyAccount', 'moneyAccount')
            ->leftJoin('t.splits', 'split')
            ->leftJoin('split.cashflowCategory', 'cashflowCategory', 'WITH', 'cashflowCategory.company = :company')
            ->leftJoin('t.counterparty', 'counterparty');

        if ($filters['categoryId'] ?? null) {
            // Фильтр из createFilteredQueryBuilder отбирает транзакции, а здесь строки
            // ещё и присоединены: без этого ограничения выгрузка по одной категории
            // вернула бы и остальные строки разбитой транзакции.
            $qb->andWhere('split.cashflowCategory IN (:cat)');
        }

        $this->orderList($qb, $filters);

        return $qb
            ->getQuery()
            // toIterable() здесь недоступен: Doctrine запрещает итерировать запрос
            // с join коллекции, а одна строка выгрузки на строку разбивки (решение D4)
            // без такого join не получается.
            //
            // Потолок: весь результат держится в памяти. Для нынешних объёмов это
            // единицы мегабайт на скалярные колонки. Если у компании появятся
            // сотни тысяч транзакций за период, метод надо переписать на DBAL
            // с iterateAssociative() и явным LEFT JOIN.
            ->getArrayResult();
    }

    /**
     * Инициализирует коллекции строк разбивки для уже загруженной страницы списка.
     *
     * Шаблоны выводят категории из строк, а ленивая OneToMany дала бы по запросу
     * на каждую транзакцию. Fetch-join прямо в пагинированный запрос делать нельзя:
     * join коллекции вместе с LIMIT режет не транзакции, а строки. Поэтому второй
     * шаг по идентификаторам уже полученной страницы — он подтягивает коллекции
     * тех же управляемых сущностей одним запросом.
     *
     * @param list<CashTransaction> $transactions
     */
    public function warmSplits(array $transactions): void
    {
        $ids = array_values(array_filter(array_map(
            static fn (CashTransaction $transaction): ?string => $transaction->getId(),
            $transactions,
        )));

        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('t')
            ->addSelect('warmSplit', 'warmCategory')
            ->leftJoin('t.splits', 'warmSplit')
            ->leftJoin('warmSplit.cashflowCategory', 'warmCategory')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Документы ОПиУ с операциями для уже загруженной страницы: остаток к распределению
     * (`getRemainingMoney()`) читает их у каждой строки. Тот же приём, что warmSplits().
     *
     * @param list<CashTransaction> $transactions
     */
    public function warmDocuments(array $transactions): void
    {
        $ids = array_values(array_filter(array_map(
            static fn (CashTransaction $transaction): ?string => $transaction->getId(),
            $transactions,
        )));

        if ([] === $ids) {
            return;
        }

        $this->createQueryBuilder('t')
            ->addSelect('warmDocument', 'warmOperation')
            ->leftJoin('t.documents', 'warmDocument')
            ->leftJoin('warmDocument.operations', 'warmOperation')
            ->where('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param array<string,string|null> $filters
     *
     * @return array{total:int,items?:list<array{id:string,category_id:?string,project_id:?string,center_id:?string,counterparty_id:?string,split:bool,unallocated:bool}>}
     */
    public function selection(Company $company, array $filters): array
    {
        $qb = $this->createFilteredQueryBuilder($company, $filters);
        if ('1' !== ($filters['onlyUnallocated'] ?? null)) {
            $this->withoutTransfers($qb);
        }
        $total = (int) (clone $qb)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
        if ($total > 500) {
            return ['total' => $total];
        }
        $this->orderList($qb, $filters);
        /** @var list<CashTransaction> $transactions */
        $transactions = $qb->setMaxResults(501)->getQuery()->getResult();
        if (count($transactions) > 500) {
            return ['total' => count($transactions)];
        }
        $this->warmSplits($transactions);
        $items = [];
        foreach ($transactions as $tx) {
            $items[] = ['id' => (string) $tx->getId(), 'category_id' => $tx->getSingleSplitCategory()?->getId(),
                'project_id' => $tx->getProjectDirection()?->getId(), 'center_id' => $tx->getResponsibilityCenterId(),
                'counterparty_id' => $tx->getCounterparty()?->getId(), 'split' => $tx->getSplits()->count() > 1,
                'unallocated' => $tx->isUnallocated()];
        }

        return ['total' => count($items), 'items' => $items];
    }

    /** @param array<string, string|null> $filters */
    private function orderList(QueryBuilder $qb, array $filters): void
    {
        $direction = 'asc' === ($filters['dir'] ?? null) ? \SortDirection::Ascending : \SortDirection::Descending;
        $key = 'amount' === ($filters['sort'] ?? null) ? 't.amount' : 't.occurredAt';
        if ('t.amount' === $key && $qb->getParameter('cat')) {
            $qb->addSelect('(SELECT SUM(part.amount) FROM App\Cash\Entity\Transaction\CashTransactionSplit part WHERE part.cashTransaction = t AND part.cashflowCategory IN (:cat)) AS HIDDEN matched');
            $key = 'matched';
        }
        $qb->orderBy($key, $direction)->addOrderBy('t.id', $direction);
    }

    private function withoutTransfers(QueryBuilder $qb): void
    {
        foreach (['sourceTransaction', 'targetTransaction'] as $leg) {
            $qb->andWhere("NOT EXISTS (SELECT 1 FROM App\\Cash\\Entity\\Transfer\\CashTransfer $leg WHERE $leg.company = :company AND $leg.$leg = t)");
        }
    }

    private function queue(QueryBuilder $qb): void
    {
        $this->withoutTransfers($qb);
        $qb->andWhere('(NOT EXISTS (SELECT 1 FROM App\Cash\Entity\Transaction\CashTransactionSplit s0 WHERE s0.cashTransaction = t)
            OR (EXISTS (SELECT 1 FROM App\Cash\Entity\Transaction\CashTransactionSplit s1 JOIN s1.cashflowCategory c1 WHERE s1.cashTransaction = t AND c1.systemCode IN (:codes))
            AND (SELECT COUNT(s2.id) FROM App\Cash\Entity\Transaction\CashTransactionSplit s2 WHERE s2.cashTransaction = t) = 1))')
            ->setParameter('codes', [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED]);
    }

    /** Разбивка, в которой часть суммы осталась на «Нераспределено». */
    private function incompleteParts(QueryBuilder $qb): void
    {
        $this->withoutTransfers($qb);
        $qb->andWhere('EXISTS (SELECT 1 FROM App\Cash\Entity\Transaction\CashTransactionSplit p1 JOIN p1.cashflowCategory pc1 WHERE p1.cashTransaction = t AND pc1.systemCode IN (:codes))
            AND (SELECT COUNT(p2.id) FROM App\Cash\Entity\Transaction\CashTransactionSplit p2 WHERE p2.cashTransaction = t) > 1')
            ->setParameter('codes', [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED]);
    }

    /**
     * Количество и суммы выборки по валюте и направлению. Фильтры статьи и очереди не действуют:
     * сводка разбора сама делит выборку по статусам.
     *
     * @param array<string, string|null> $filters
     *
     * @return list<array{currency: string, direction: string, count: int, amount: string}>
     */
    public function assignmentTotals(Company $company, array $filters, bool $transfers): array
    {
        $qb = $this->createFilteredQueryBuilder($company, ['categoryId' => null, 'onlyUnallocated' => null] + $filters);
        if ($transfers) {
            $qb->andWhere('EXISTS (SELECT 1 FROM App\Cash\Entity\Transfer\CashTransfer tr WHERE tr.company = :company AND (tr.sourceTransaction = t OR tr.targetTransaction = t))');
        } else {
            $this->withoutTransfers($qb);
        }
        /** @var list<array{currency: string, direction: CashDirection, count: int|string, amount: string}> $rows */
        $rows = $qb->select('t.currency AS currency', 't.direction AS direction', 'COUNT(t.id) AS count', 'SUM(t.amount) AS amount')
            ->groupBy('t.currency')->addGroupBy('t.direction')->getQuery()->getArrayResult();

        return array_map(static fn (array $row): array => ['currency' => $row['currency'], 'direction' => $row['direction']->value, 'count' => (int) $row['count'], 'amount' => bcadd($row['amount'], '0', 2)], $rows);
    }

    /**
     * Операции, которым ещё нужна статья: скалярно, без сущностей и запросов по строке.
     * У неполной разбивки open_amount — только неразмеченная часть.
     *
     * @param array<string, string|null> $filters
     *
     * @return list<array{id: string, occurredAt: \DateTimeImmutable, direction: CashDirection, amount: string, currency: string, description: ?string, accountId: string, accountName: string, counterpartyId: ?string, counterpartyName: ?string, counterpartyDisplayName: ?string, projectName: ?string, documents: int|string, openAmount: ?string}>
     */
    public function assignmentRows(Company $company, array $filters, bool $parts): array
    {
        $qb = $this->createFilteredQueryBuilder($company, ['categoryId' => null, 'onlyUnallocated' => null] + $filters);
        $parts ? $this->incompleteParts($qb) : $this->queue($qb);
        $qb->select('t.id AS id', 't.occurredAt AS occurredAt', 't.direction AS direction', 't.amount AS amount', 't.currency AS currency', 't.description AS description',
            'account.id AS accountId', 'account.name AS accountName', 'party.id AS counterpartyId', 'party.name AS counterpartyName', 'party.displayName AS counterpartyDisplayName', 'project.name AS projectName')
            ->addSelect('(SELECT COUNT(od.id) FROM App\Finance\Entity\Document od WHERE od.cashTransaction = t AND od.deletedAt IS NULL) AS documents')
            ->addSelect('(SELECT SUM(os.amount) FROM App\Cash\Entity\Transaction\CashTransactionSplit os JOIN os.cashflowCategory oc WHERE os.cashTransaction = t AND oc.systemCode IN (:codes)) AS openAmount')
            ->innerJoin('t.moneyAccount', 'account')
            ->leftJoin('t.counterparty', 'party')
            ->leftJoin('t.projectDirection', 'project')
            ->orderBy('t.occurredAt', \SortDirection::Descending)->addOrderBy('t.id', \SortDirection::Descending);

        /** @var list<array{id: string, occurredAt: \DateTimeImmutable, direction: CashDirection, amount: string, currency: string, description: ?string, accountId: string, accountName: string, counterpartyId: ?string, counterpartyName: ?string, counterpartyDisplayName: ?string, projectName: ?string, documents: int|string, openAmount: ?string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return $rows;
    }

    /**
     * Последние за полгода операции контрагента, у которых другая статья или её нет: до $limit.
     *
     * @return list<CashTransaction>
     */
    public function findOutsideCategory(string $companyId, string $counterpartyId, CashDirection $direction, string $categoryId, int $limit): array
    {
        /** @var list<CashTransaction> $rows */
        $rows = $this->createQueryBuilder('t')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->andWhere('IDENTITY(t.counterparty) = :counterpartyId')
            ->andWhere('t.direction = :direction')
            ->andWhere('t.deletedAt IS NULL')
            ->andWhere('t.occurredAt >= :from')
            ->andWhere('t.cashflowCategory IS NULL OR IDENTITY(t.cashflowCategory) != :categoryId')
            ->setParameter('companyId', $companyId)
            ->setParameter('counterpartyId', $counterpartyId)
            ->setParameter('direction', $direction)
            ->setParameter('categoryId', $categoryId)
            ->setParameter('from', new \DateTimeImmutable('today -6 months'))
            ->orderBy('t.occurredAt', \SortDirection::Descending)
            ->addOrderBy('t.id', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $rows;
    }

    /**
     * Операции пакета вместе с разбивкой и документами, включая удалённые; прежнее состояние в памяти обновляется.
     *
     * @param list<string> $ids
     *
     * @return array<string, CashTransaction> по ID, в порядке ID
     */
    public function findForAssignment(array $ids, string $companyId, bool $lock = false): array
    {
        if ([] === $ids) {
            return [];
        }
        if ($lock) {
            $this->getEntityManager()->getConnection()->executeQuery(
                'SELECT id FROM cash_transaction WHERE company_id = :company AND id IN (:ids) ORDER BY id FOR UPDATE',
                ['company' => $companyId, 'ids' => $ids],
                ['ids' => ArrayParameterType::STRING],
            );
        }
        /** @var list<CashTransaction> $rows */
        $rows = $this->createQueryBuilder('t')
            ->addSelect('account', 'split', 'category', 'document')
            ->innerJoin('t.moneyAccount', 'account')
            ->leftJoin('t.splits', 'split')
            ->leftJoin('split.cashflowCategory', 'category')
            ->leftJoin('t.documents', 'document')
            ->andWhere('t.id IN (:ids)')
            ->andWhere('IDENTITY(t.company) = :companyId')
            ->setParameter('ids', $ids)
            ->setParameter('companyId', $companyId)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->getId()] = $row;
        }
        ksort($result);

        return $result;
    }

    public function countDeletedByImport(string $companyId, string $importLogId): int
    {
        return (int) $this->createQueryBuilder('t')->select('COUNT(t.id)')
            ->andWhere('IDENTITY(t.company) = :company AND t.importLogId = :import AND t.deletedAt IS NOT NULL')
            ->setParameter('company', $companyId)->setParameter('import', $importLogId)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Операции для расчёта предложений правил: своя identity map, порции по 200.
     *
     * @param list<string> $ids
     *
     * @return iterable<CashTransaction>
     */
    public function iterateForSuggestions(string $companyId, array $ids): iterable
    {
        $em = $this->getEntityManager();
        $reader = new EntityManager($em->getConnection(), $em->getConfiguration());
        foreach (array_chunk($ids, 200) as $chunk) {
            yield from $reader->createQueryBuilder()
                ->select('t', 'account', 'party', 'category', 'project', 'split', 'company')
                ->from(CashTransaction::class, 't')
                ->innerJoin('t.company', 'company')
                ->innerJoin('t.moneyAccount', 'account')
                ->leftJoin('t.counterparty', 'party')
                ->leftJoin('t.cashflowCategory', 'category')
                ->leftJoin('t.projectDirection', 'project')
                ->leftJoin('t.splits', 'split')
                ->where('company.id = :company AND t.id IN (:ids) AND t.deletedAt IS NULL')
                ->setParameter('company', $companyId)
                ->setParameter('ids', $chunk)
                ->getQuery()->getResult();
            $reader->clear();
        }
    }

    /** @param array<string, string|null> $filters */
    public function countUnallocated(Company $company, array $filters): int
    {
        $filters['onlyUnallocated'] = '1';

        return (int) $this->createFilteredQueryBuilder($company, $filters)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
    }

    /**
     * @param array<string, string|null> $filters
     *
     * @return list<array{currency:string,inflow:string,outflow:string,net:string}>
     */
    public function totals(Company $company, array $filters): array
    {
        $qb = $this->createFilteredQueryBuilder($company, $filters);
        if ('1' !== ($filters['onlyUnallocated'] ?? null)) {
            $this->withoutTransfers($qb);
        }
        $amount = 't.amount';
        if ($qb->getParameter('cat')) {
            $qb->innerJoin('t.splits', 'matchedPart', 'WITH', 'matchedPart.cashflowCategory IN (:cat)');
            $amount = 'matchedPart.amount';
        }
        $rows = $qb->select('t.currency AS currency',
            "SUM(CASE WHEN t.direction = 'INFLOW' THEN $amount ELSE 0 END) AS inflow",
            "SUM(CASE WHEN t.direction = 'OUTFLOW' THEN $amount ELSE 0 END) AS outflow")
            ->groupBy('t.currency')->orderBy('t.currency', \SortDirection::Ascending)->getQuery()->getArrayResult();
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['currency' => $row['currency'], 'inflow' => bcadd($row['inflow'], '0', 2), 'outflow' => bcadd($row['outflow'], '0', 2), 'net' => bcsub($row['inflow'], $row['outflow'], 2)];
        }

        return $result;
    }

    /**
     * @param array<string, string|null> $filters
     */
    private function createFilteredQueryBuilder(Company $company, array $filters): QueryBuilder
    {
        $qb = $this->createQueryBuilder('t')
            ->andWhere('t.company = :company')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $company);

        if ($filters['dateFrom'] ?? null) {
            $qb->andWhere('t.occurredAt >= :df')->setParameter('df', new \DateTimeImmutable($filters['dateFrom']));
        }
        if ($filters['dateTo'] ?? null) {
            $qb->andWhere('t.occurredAt <= :dt')->setParameter('dt', new \DateTimeImmutable($filters['dateTo']));
        }
        if ('onec' === ($filters['importSource'] ?? null)) {
            $qb->andWhere('t.importSource = :importSource')->setParameter('importSource', 'onec');
        }
        if ($filters['importId'] ?? null) {
            $qb->andWhere('t.importLogId = :importLog')->setParameter('importLog', $filters['importId']);
        }
        if ($filters['accountId'] ?? null) {
            $qb->andWhere('t.moneyAccount = :acc')->setParameter('acc', $filters['accountId']);
        }
        if ($filters['categoryId'] ?? null) {
            // Фильтр по строкам разбивки: транзакция попадает в выдачу, если её содержит
            // хотя бы одна строка, и показывается суммой именно этой строки.
            $categoryIds = '1' === ($filters['includeChildren'] ?? null)
                ? $this->categoryWithDescendantIds($company, $filters['categoryId'])
                : [$filters['categoryId']];
            $qb->andWhere('EXISTS (SELECT 1 FROM App\\Cash\\Entity\\Transaction\\CashTransactionSplit fs WHERE fs.cashTransaction = t AND fs.cashflowCategory IN (:cat))')
                ->setParameter('cat', $categoryIds);
        }
        if ($filters['projectIds'] ?? null) {
            $qb->andWhere('IDENTITY(t.projectDirection) IN (:projectIds)')
                ->setParameter('projectIds', CashTransactionFilters::uuidList($filters['projectIds']));
        }
        if ($filters['centerIds'] ?? null) {
            $qb->andWhere('t.responsibilityCenterId IN (:centerIds)')
                ->setParameter('centerIds', CashTransactionFilters::uuidList($filters['centerIds']));
        }
        if ($filters['counterpartyId'] ?? null) {
            $qb->andWhere('t.counterparty = :cp')->setParameter('cp', $filters['counterpartyId']);
        }
        if ($filters['direction'] ?? null) {
            $qb->andWhere('t.direction = :dir')->setParameter('dir', $filters['direction']);
        }
        if ($filters['currency'] ?? null) {
            $qb->andWhere('t.currency = :currency')->setParameter('currency', $filters['currency']);
        }
        if ($filters['amountMin'] ?? null) {
            $qb->andWhere('t.amount >= :amin')->setParameter('amin', $filters['amountMin']);
        }
        if ($filters['amountMax'] ?? null) {
            $qb->andWhere('t.amount <= :amax')->setParameter('amax', $filters['amountMax']);
        }
        if ('1' === ($filters['onlyUnallocated'] ?? null)) {
            $this->queue($qb);
        }
        $search = trim($filters['q'] ?? '');
        if ('' !== $search) {
            $qb->leftJoin('t.counterparty', 'searchedParty', 'WITH', 'searchedParty.company = :company');
            $conditions = [];
            foreach (['t.description', 'searchedParty.name', 'searchedParty.displayName', 'searchedParty.inn'] as $column) {
                $conditions[] = "LOWER($column) LIKE LOWER(:q) ESCAPE '!'";
            }
            $qb->setParameter('q', '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%');
            $number = str_replace([',', ' ', "\u{00a0}", "\u{202f}"], ['.', '', '', ''], $search);
            if (preg_match('/^\d{1,16}(?:\.\d{1,2})?$/D', $number)) {
                if (str_contains($number, '.')) {
                    $conditions[] = 't.amount = :number';
                } else {
                    $conditions[] = '(t.amount >= :number AND t.amount < :next)';
                    $qb->setParameter('next', bcadd($number, '1', 0));
                }
                $qb->setParameter('number', $number);
            }
            $qb->andWhere('('.implode(' OR ', $conditions).')');
        }

        return $qb;
    }

    /**
     * Статья и все её потомки внутри компании; чужая статья поддерева не даёт.
     *
     * @return list<string>
     */
    public function categoryWithDescendantIds(Company $company, string $categoryId): array
    {
        /** @var list<array{id: string, parentId: string|null}> $rows */
        $rows = $this->getEntityManager()->createQueryBuilder()
            ->select('c.id AS id', 'IDENTITY(c.parent) AS parentId')
            ->from(CashflowCategory::class, 'c')
            ->where('c.company = :company')
            ->setParameter('company', $company)
            ->getQuery()
            ->getArrayResult();

        $children = [];
        foreach ($rows as $row) {
            if (null !== $row['parentId']) {
                $children[(string) $row['parentId']][] = (string) $row['id'];
            }
        }

        $ids = [$categoryId];
        $seen = [$categoryId => true];
        for ($i = 0; $i < \count($ids); ++$i) {
            foreach ($children[$ids[$i]] ?? [] as $childId) {
                if (!isset($seen[$childId])) {
                    $seen[$childId] = true;
                    $ids[] = $childId;
                }
            }
        }

        return $ids;
    }
}
