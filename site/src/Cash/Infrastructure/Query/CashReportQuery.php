<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashflowReportRow;
use App\Cash\Application\DTO\CashflowReportRowFilter;
use App\Cash\Application\DTO\CashStatementLine;
use App\Cash\Application\DTO\MoneyAccountDailyBalanceRow;
use App\Cash\Application\DTO\MoneyAccountOpeningBalance;
use App\Cash\Application\DTO\RubValuedTransferLeg;
use App\Cash\Entity\Accounts\MoneyAccount;
use App\Cash\Entity\Accounts\MoneyAccountDailyBalance;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Entity\Transfer\CashTransfer;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Webmozart\Assert\Assert;

/**
 * Выборки для отчётов вне модуля Cash. Читается только через `CashFacade`.
 *
 * Запросы перенесены без изменения условий: выписка — из
 * `Finance\Controller\ReportTransactionsStatementController` (этап 7.2 плана Cash),
 * отчёт ДДС — из `Report\Cashflow\CashflowReportBuilder`.
 */
final readonly class CashReportQuery
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * Строки регистра остатков за период, начиная с даты открытия счёта; пустой
     * `$accountIds` — все счета компании.
     *
     * @param list<string> $accountIds
     *
     * @return list<MoneyAccountDailyBalanceRow> по возрастанию даты
     */
    public function listDailyBalances(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, array $accountIds): array
    {
        Assert::uuid($companyId);
        if ($from > $to) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select('b')
            ->from(MoneyAccountDailyBalance::class, 'b')
            ->innerJoin('b.moneyAccount', 'a')
            ->addSelect('a')
            ->where('b.company = :company')
            ->andWhere('b.date BETWEEN :from AND :to')
            ->andWhere('b.date >= a.openingBalanceDate')
            ->setParameter('company', $companyId)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('b.date', \SortDirection::Ascending);

        if ([] !== $accountIds) {
            $qb->andWhere('a.id IN (:accountIds)')
                ->setParameter('accountIds', $accountIds);
        }

        /** @var list<MoneyAccountDailyBalance> $rows */
        $rows = $qb->getQuery()->getResult();

        return array_map(static fn (MoneyAccountDailyBalance $row): MoneyAccountDailyBalanceRow => new MoneyAccountDailyBalanceRow(
            $row->getDate()->format('Y-m-d'),
            (string) $row->getMoneyAccount()->getId(),
            $row->getOpeningBalance(),
            $row->getClosingBalance(),
        ), $rows);
    }

    /**
     * Строки выписки за период: по строке на каждую строку разбивки, транзакция
     * без разбивки — одной строкой. С `$categoryId` остаются только строки этой
     * статьи, поэтому разбитая транзакция показывается суммой выбранной строки.
     *
     * Частичная гидрация работает только для транзакций, которых ещё нет в
     * identity map: повторный вызов в том же EntityManager вернёт уже загруженные
     * коллекции разбивок целиком. Контроллер выписки вызывает метод один раз за
     * запрос. Пустая строка и '0' в фильтрах значат «без фильтра» (как в контроллере).
     *
     * @return list<CashStatementLine> по времени операции, затем по id транзакции
     */
    public function listStatementLines(
        string $companyId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?string $accountId,
        ?string $categoryId,
    ): array {
        Assert::uuid($companyId);

        $qb = $this->em->createQueryBuilder()
            ->select('t')
            ->from(CashTransaction::class, 't')
            ->leftJoin('t.counterparty', 'counterparty')
            ->addSelect('counterparty')
            // LEFT JOIN обязателен: транзакция без категории строк не имеет, и на INNER
            // она молча пропала бы из ведомости.
            ->leftJoin('t.splits', 'split')
            ->addSelect('split')
            ->leftJoin('split.cashflowCategory', 'category')
            ->addSelect('category')
            ->where('t.company = :company')
            ->andWhere('t.occurredAt BETWEEN :from AND :to')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $companyId)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59))
            ->orderBy('t.occurredAt', \SortDirection::Ascending)
            ->addOrderBy('t.id', \SortDirection::Ascending);

        if (null !== $accountId && '' !== $accountId && '0' !== $accountId) {
            $qb->andWhere('IDENTITY(t.moneyAccount) = :accountId')
                ->setParameter('accountId', $accountId);
        }

        if (null !== $categoryId && '' !== $categoryId && '0' !== $categoryId) {
            // Фильтр оставляет только совпавшие строки разбивки, поэтому коллекция
            // гидрируется частично. Для read-only отчёта это и нужно: транзакция,
            // разбитая на несколько категорий, показывается суммой выбранной строки,
            // а не всей транзакции — иначе итог ведомости не сошёлся бы с отчётом ДДС.
            $qb->andWhere('IDENTITY(split.cashflowCategory) = :categoryId')
                ->setParameter('categoryId', $categoryId);
        }

        $lines = [];
        /** @var list<CashTransaction> $transactions */
        $transactions = $qb->getQuery()->getResult();
        foreach ($transactions as $transaction) {
            $counterpartyName = $transaction->getCounterparty()?->getName();
            $description = $transaction->getDescription() ?? '';

            $splits = $transaction->getSplits();
            if ($splits->isEmpty()) {
                $lines[] = new CashStatementLine(
                    $transaction->getOccurredAt(),
                    $transaction->getExternalId(),
                    $counterpartyName,
                    $description,
                    $transaction->getDirection(),
                    $transaction->getAmount(),
                    null,
                    null,
                );

                continue;
            }

            foreach ($splits as $split) {
                $category = $split->getCashflowCategory();
                $lines[] = new CashStatementLine(
                    $transaction->getOccurredAt(),
                    $transaction->getExternalId(),
                    $counterpartyName,
                    $description,
                    $transaction->getDirection(),
                    $split->getAmount(),
                    (string) $category->getId(),
                    $category->getName(),
                );
            }
        }

        return $lines;
    }

    /**
     * Строки отчёта ДДС за период: по строке разбивки. Порядок не задан, как и раньше.
     *
     * @return list<CashflowReportRow>
     */
    public function listCashflowReportRows(
        string $companyId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        CashflowReportRowFilter $filter,
    ): array {
        Assert::uuid($companyId);

        $qb = $this->em->createQueryBuilder()
            ->from(CashTransaction::class, 't')
            ->select(
                'IDENTITY(split.cashflowCategory) AS category',
                'IDENTITY(t.projectDirection) AS project_id',
                'project.name AS project_name',
                't.responsibilityCenterId AS responsibility_center_id',
                't.direction',
                'split.amount',
                't.currency',
                't.occurredAt',
                't.id AS transaction_id',
            )
            // LEFT JOIN, а не INNER: транзакция без категории строк не имеет и в отчёт
            // не попадает по проверке категории в отчёте — ровно как раньше по пустой колонке.
            ->leftJoin('t.splits', 'split')
            ->leftJoin('t.projectDirection', 'project')
            ->where('t.company = :company')
            ->andWhere('t.occurredAt BETWEEN :from AND :to')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('company', $companyId)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59));

        if ($filter->dashboardScope) {
            // Тот же охват, что у sumGrossTurnoverExcludingTransfers() ниже.
            $qb->innerJoin('split.cashflowCategory', 'cashflowCategory')
                ->andWhere('t.currency = :dashboardCurrency')
                ->andWhere('t.isTransfer = :dashboardTransfer')
                ->andWhere('cashflowCategory.flowKind != :technicalFlowKind')
                ->setParameter('dashboardCurrency', $filter->dashboardCurrency)
                ->setParameter('dashboardTransfer', false)
                ->setParameter('technicalFlowKind', CashflowFlowKind::TECHNICAL);

            if (null !== $filter->dashboardFlowKind) {
                $qb->andWhere('cashflowCategory.flowKind = :dashboardFlowKind')
                    ->andWhere('(cashflowCategory.systemCode IS NULL OR cashflowCategory.systemCode NOT IN (:dashboardUnallocatedCodes))')
                    ->setParameter('dashboardFlowKind', $filter->dashboardFlowKind)
                    ->setParameter('dashboardUnallocatedCodes', [
                        CashflowCategory::CODE_UNALLOCATED,
                        CashflowCategory::SYSTEM_UNALLOCATED,
                    ]);
            }
        }

        if (null !== $filter->currency) {
            $qb->andWhere('t.currency = :companyCurrency')
                ->setParameter('companyCurrency', $filter->currency);
        }

        if (null !== $filter->projectDirectionIds) {
            $qb->andWhere('IDENTITY(t.projectDirection) IN (:projectDirectionIds)')
                ->setParameter('projectDirectionIds', $filter->projectDirectionIds);
        }

        if (null !== $filter->responsibilityCenterIds) {
            $qb->andWhere('t.responsibilityCenterId IN (:responsibilityCenterIds)')
                ->setParameter('responsibilityCenterIds', $filter->responsibilityCenterIds);
        } elseif (null !== $filter->responsibilityCenterId) {
            $qb->andWhere('t.responsibilityCenterId = :responsibilityCenterId')
                ->setParameter('responsibilityCenterId', $filter->responsibilityCenterId);
        }

        /** @var list<array{category: string|null, project_id: string|null, project_name: string|null, responsibility_center_id: string|null, direction: CashDirection|string, amount: string|null, currency: string, occurredAt: \DateTimeImmutable, transaction_id: string}> $rows */
        $rows = $qb->getQuery()->getArrayResult();

        return array_map(static fn (array $row): CashflowReportRow => new CashflowReportRow(
            null === $row['category'] ? null : (string) $row['category'],
            null === $row['project_id'] ? null : (string) $row['project_id'],
            $row['project_name'],
            $row['responsibility_center_id'],
            $row['direction'] instanceof CashDirection ? $row['direction'] : CashDirection::from($row['direction']),
            $row['amount'],
            $row['currency'],
            $row['occurredAt'],
            $row['transaction_id'],
        ), $rows);
    }

    /**
     * Иностранные ноги неудалённых кросс-валютных переводов периода с рублёвой суммой парной
     * ноги. Перевод между валютами возможен только с рублём (`FiatCurrency::canTransferTo`),
     * дата у ног одна (инвариант `CashTransfer`), поэтому период проверяется по списанию.
     *
     * @return list<RubValuedTransferLeg>
     */
    public function listRubValuedTransferLegs(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        Assert::uuid($companyId);

        /** @var list<array{source_id: string, source_amount: string, source_currency: string, target_id: string, target_amount: string, source_account: string, target_account: string, transfer_date: \DateTimeImmutable}> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select(
                'source.id AS source_id',
                'source.amount AS source_amount',
                'source.currency AS source_currency',
                'IDENTITY(source.moneyAccount) AS source_account',
                'IDENTITY(target.moneyAccount) AS target_account',
                'source.occurredAt AS transfer_date',
                'target.id AS target_id',
                'target.amount AS target_amount',
            )
            ->from(CashTransfer::class, 'transfer')
            ->innerJoin('transfer.sourceTransaction', 'source')
            ->innerJoin('transfer.targetTransaction', 'target')
            ->where('transfer.company = :company')
            ->andWhere('transfer.deletedAt IS NULL')
            ->andWhere('source.deletedAt IS NULL')
            ->andWhere('target.deletedAt IS NULL')
            ->andWhere('source.occurredAt BETWEEN :from AND :to')
            ->andWhere('source.currency <> target.currency')
            ->andWhere('source.currency = :rub OR target.currency = :rub')
            ->setParameter('company', $companyId)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59))
            ->setParameter('rub', FiatCurrency::RUB->value)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): RubValuedTransferLeg => FiatCurrency::RUB->value === $row['source_currency']
            ? new RubValuedTransferLeg($row['target_id'], $row['target_amount'], $row['source_amount'], $row['target_account'], $row['transfer_date']->format('Y-m-d'), CashDirection::INFLOW->value)
            : new RubValuedTransferLeg($row['source_id'], $row['source_amount'], $row['target_amount'], $row['source_account'], $row['transfer_date']->format('Y-m-d'), CashDirection::OUTFLOW->value), $rows);
    }

    /**
     * Входящий остаток каждого счёта на начало дня `$date` в порядке `$accounts`:
     * входящий остаток строки регистра за этот день; иначе исходящий остаток
     * последней строки до него, но не раньше даты открытия счёта; иначе входящий
     * остаток самого счёта. Один запрос вместо двух на счёт, по строке на счёт.
     *
     * @param non-empty-list<string> $companyIds
     * @param list<MoneyAccount> $accounts
     *
     * @return list<MoneyAccountOpeningBalance>
     */
    public function listOpeningBalancesAtDate(array $companyIds, \DateTimeImmutable $date, array $accounts): array
    {
        Assert::notEmpty($companyIds);
        Assert::allUuid($companyIds);
        if ([] === $accounts) {
            return [];
        }

        $date = $date->setTime(0, 0);
        /** @var list<MoneyAccountDailyBalance> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('b', 'a')
            ->from(MoneyAccountDailyBalance::class, 'b')
            ->innerJoin('b.moneyAccount', 'a')
            ->where('a.company IN (:companyIds)')
            ->andWhere('b.company = a.company')
            ->andWhere('a.id IN (:accountIds)')
            // Только последняя подходящая строка счёта — без истории регистра целиком.
            ->andWhere(sprintf(
                'b.date = (SELECT MAX(b2.date) FROM %s b2 WHERE b2.moneyAccount = a AND b2.company = a.company'
                .' AND (b2.date = :date OR (b2.date < :date AND b2.date >= a.openingBalanceDate)))',
                MoneyAccountDailyBalance::class,
            ))
            ->setParameter('companyIds', $companyIds)
            ->setParameter('accountIds', array_map(static fn (MoneyAccount $a): string => (string) $a->getId(), $accounts))
            ->setParameter('date', $date)
            ->orderBy('a.id', \SortDirection::Ascending)
            ->addOrderBy('b.date', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        $latest = [];
        foreach ($rows as $row) {
            $accountId = (string) $row->getMoneyAccount()->getId();
            $latest[$accountId] ??= $row;
        }

        $result = [];
        foreach ($accounts as $account) {
            $accountId = (string) $account->getId();
            $row = $latest[$accountId] ?? null;
            $opening = match (true) {
                null === $row => $account->getOpeningBalance(),
                $row->getDate()->format('Y-m-d') === $date->format('Y-m-d') => $row->getOpeningBalance(),
                default => $row->getClosingBalance(),
            };
            $result[] = new MoneyAccountOpeningBalance($accountId, $account->getCurrency(), $opening, $account->getName());
        }

        return $result;
    }

    /**
     * Обороты по счетам в их валюте за период; `isTransfer` не исключается —
     * оборот счёта следует направлению каждой транзакции.
     * `$beforeOpeningOnly` — только операции до даты начального остатка счёта: регистр их не учитывает.
     *
     * @param list<string> $accountIds
     *
     * @return array<string, array{inflow: string, outflow: string}>
     */
    public function sumTurnoversByAccount(string $companyId, array $accountIds, \DateTimeImmutable $from, \DateTimeImmutable $to, bool $beforeOpeningOnly = false): array
    {
        Assert::uuid($companyId);
        if ([] === $accountIds) {
            return [];
        }

        $qb = $this->em->createQueryBuilder()
            ->select(
                'IDENTITY(t.moneyAccount) as accountId',
                'SUM(CASE WHEN t.direction = :inflow THEN t.amount ELSE 0 END) as inflow',
                'SUM(CASE WHEN t.direction = :outflow THEN t.amount ELSE 0 END) as outflow'
            )
            ->from(CashTransaction::class, 't')
            ->join('t.moneyAccount', 'ma')
            ->where('t.company = :company')
            ->andWhere('IDENTITY(t.moneyAccount) IN (:accountIds)')
            ->andWhere('t.currency = ma.currency')
            ->andWhere('t.occurredAt BETWEEN :from AND :to')
            ->andWhere('t.deletedAt IS NULL')
            ->groupBy('accountId')
            ->setParameter('company', $companyId)
            ->setParameter('accountIds', $accountIds)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59))
            ->setParameter('inflow', CashDirection::INFLOW)
            ->setParameter('outflow', CashDirection::OUTFLOW);
        if ($beforeOpeningOnly) {
            $qb->andWhere('t.occurredAt < ma.openingBalanceDate');
        }

        $byAccountId = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $accountId = (string) $row['accountId'];
            $byAccountId[$accountId] = [
                'inflow' => bcadd((string) ($row['inflow'] ?? '0'), '0', 2),
                'outflow' => bcadd((string) ($row['outflow'] ?? '0'), '0', 2),
            ];
        }

        return $byAccountId;
    }

    /**
     * Валовые обороты по положительным строкам разбивки в разрезе направления
     * транзакции. Переводы и технические статьи исключены; с `$flowKind` — только
     * этот вид потока без «нераспределённого».
     *
     * @return array{inflow: string, outflow: string}
     */
    public function sumGrossTurnoverExcludingTransfers(
        string $companyId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        string $currency,
        ?CashflowFlowKind $flowKind,
    ): array {
        Assert::uuid($companyId);
        $qb = $this->em->createQueryBuilder()
            ->select(
                'COALESCE(SUM(CASE WHEN t.direction = :inflow THEN split.amount ELSE 0 END), 0) AS inflow',
                'COALESCE(SUM(CASE WHEN t.direction = :outflow THEN split.amount ELSE 0 END), 0) AS outflow',
            )
            ->from(CashTransaction::class, 't')
            ->innerJoin('t.splits', 'split')
            ->innerJoin('split.cashflowCategory', 'category')
            ->where('t.company = :company')
            ->andWhere('t.occurredAt BETWEEN :from AND :to')
            ->andWhere('t.currency = :currency')
            ->andWhere('t.isTransfer = :isTransfer')
            ->andWhere('t.deletedAt IS NULL')
            ->andWhere('category.flowKind != :technicalFlowKind')
            ->setParameter('company', $companyId)
            ->setParameter('from', $from->setTime(0, 0))
            ->setParameter('to', $to->setTime(23, 59, 59))
            ->setParameter('currency', $currency)
            ->setParameter('isTransfer', false)
            ->setParameter('technicalFlowKind', CashflowFlowKind::TECHNICAL)
            ->setParameter('inflow', CashDirection::INFLOW)
            ->setParameter('outflow', CashDirection::OUTFLOW);

        if (null !== $flowKind) {
            $qb->andWhere('category.flowKind = :flowKind')
                ->andWhere('(category.systemCode IS NULL OR category.systemCode NOT IN (:unallocatedCodes))')
                ->setParameter('flowKind', $flowKind)
                ->setParameter('unallocatedCodes', [
                    CashflowCategory::CODE_UNALLOCATED,
                    CashflowCategory::SYSTEM_UNALLOCATED,
                ]);
        }

        $row = $qb->getQuery()->getSingleResult(Query::HYDRATE_ARRAY);

        return [
            'inflow' => bcadd((string) ($row['inflow'] ?? '0'), '0', 2),
            'outflow' => bcadd((string) ($row['outflow'] ?? '0'), '0', 2),
        ];
    }

    /**
     * Оба конца живой пары должны принадлежать этой же компании. Одинокая
     * пометка is_transfer сама по себе не подтверждает внутренний перевод.
     *
     * @return array<string,array{incoming:string,outgoing:string,last:?string,has_balance:bool}>
     */
    public function accountFacts(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(<<<'SQL'
            WITH internal AS (
                SELECT tr.source_transaction_id, tr.target_transaction_id
                FROM cash_transfer tr
                JOIN cash_transaction s ON s.id=tr.source_transaction_id AND s.company_id=tr.company_id AND s.deleted_at IS NULL
                JOIN cash_transaction d ON d.id=tr.target_transaction_id AND d.company_id=tr.company_id AND d.deleted_at IS NULL
                JOIN money_account sa ON sa.id=s.money_account_id AND sa.company_id=tr.company_id
                JOIN money_account da ON da.id=d.money_account_id AND da.company_id=tr.company_id
                WHERE tr.company_id=:company AND tr.deleted_at IS NULL
            ), legs AS (
                SELECT source_transaction_id AS id FROM internal
                UNION SELECT target_transaction_id FROM internal
            )
            SELECT a.id, MAX(t.occurred_at)::date AS last_day,
                SUM(t.amount) FILTER (WHERE l.id IS NOT NULL AND t.direction='INFLOW' AND t.occurred_at>=:start) AS incoming,
                SUM(t.amount) FILTER (WHERE l.id IS NOT NULL AND t.direction='OUTFLOW' AND t.occurred_at>=:start) AS outgoing,
                EXISTS (SELECT 1 FROM money_account_daily_balance b WHERE b.company_id=a.company_id
                    AND b.money_account_id=a.id AND b.date BETWEEN :start AND :finish AND b.date>=a.opening_balance_date
                    AND (b.opening_balance<>0 OR b.closing_balance<>0)) AS has_balance
            FROM money_account a
            LEFT JOIN cash_transaction t ON t.company_id=a.company_id AND t.money_account_id=a.id AND t.currency=a.currency
                AND t.deleted_at IS NULL AND t.occurred_at<CAST(:finish AS date)+1
            LEFT JOIN legs l ON l.id=t.id
            WHERE a.company_id=:company
            GROUP BY a.id
            SQL, ['company' => $companyId, 'start' => $from->format('Y-m-d'), 'finish' => $to->format('Y-m-d')]);
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['id']] = ['incoming' => (string) ($row['incoming'] ?? '0.00'), 'outgoing' => (string) ($row['outgoing'] ?? '0.00'), 'last' => $row['last_day'], 'has_balance' => (bool) $row['has_balance']];
        }

        return $result;
    }
}
