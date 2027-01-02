<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Balance\Api\Response\BalanceCardAccount;
use App\Balance\Api\Response\BalanceCardMove;
use App\Balance\Api\Response\BalanceCardView;
use App\Balance\Api\Response\BalanceTurnover;
use App\Balance\Application\CashPostingSettings;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Http\LedgerPeriod;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Intl\Currencies;

/**
 * Карточка счёта или статьи: движения сверху свежие, остаток после каждого документа.
 *
 * @phpstan-type Filters array{search: string, direction: string, account_id: string}
 */
final readonly class CardQuery
{
    public const int PER_PAGE = 50;
    public const array NO_FILTERS = ['search' => '', 'direction' => '', 'account_id' => ''];
    /** Счетов второй стороны в строке; остальные — числом. */
    private const int COUNTERPARTS = 2;

    public function __construct(private Connection $db, private LedgerQuery $ledger)
    {
    }

    /** @param Filters $filters `account_id` у счёта не применяется */
    public function account(string $companyId, string $id, LedgerPeriod $period, bool $canManage, array $filters = self::NO_FILTERS, int $page = 1): BalanceCardView
    {
        return $this->ledger->snapshot(function () use ($companyId, $id, $period, $canManage, $filters, $page): BalanceCardView {
            // UUID в адресе бывает заглавными буквами: дальше id сравнивается строкой.
            $id = (string) $this->ledger->account($companyId, $id)['id'];

            return $this->card($companyId, static fn (array $account): bool => $account['id'] === $id, $period, $canManage, ['account_id' => ''] + $filters, $page);
        });
    }

    /** @param Filters $filters */
    public function article(string $companyId, string $id, LedgerPeriod $period, bool $canManage, array $filters = self::NO_FILTERS, int $page = 1): BalanceCardView
    {
        return $this->ledger->snapshot(function () use ($companyId, $id, $period, $canManage, $filters, $page): BalanceCardView {
            $id = (string) $this->ledger->category($companyId, $id)['id'];
            $order = [];
            foreach ($this->ledger->categories($companyId) as $article) {
                if ($article['id'] === $id || isset($order[$article['parent_id'] ?? ''])) {
                    $order[(string) $article['id']] = \count($order);
                }
            }

            return $this->card($companyId, static fn (array $account): bool => isset($order[$account['article_id']]), $period, $canManage, $filters, $page, $order);
        });
    }

    /**
     * @param \Closure(array<string, mixed>): bool $belongs
     * @param Filters $filters
     * @param array<string, int> $order место статьи в дереве
     */
    private function card(string $companyId, \Closure $belongs, LedgerPeriod $period, bool $canManage, array $filters, int $page, array $order = []): BalanceCardView
    {
        if (!\in_array($filters['direction'], ['', 'increase', 'decrease'], true)) {
            throw new BalanceLedgerException('Неизвестное значение фильтра.');
        }
        $book = $this->ledger->book($companyId);
        $statement = $this->ledger->statement($companyId, $period->from, $period->to);
        /** @var list<array<string, mixed>> $accounts */
        $accounts = array_values(array_filter($statement['accounts'], $belongs));
        // Внутри статьи ведомость уже упорядочена по названию счёта.
        usort($accounts, static fn (array $a, array $b): int => ($order[$a['article_id']] ?? 0) <=> ($order[$b['article_id']] ?? 0));
        $ids = array_map(strval(...), array_column($accounts, 'id'));
        if ('' !== $filters['account_id'] && !\in_array($filters['account_id'], $ids, true)) {
            throw new BalanceLedgerException('Счет не найден.', 404);
        }
        $amounts = BalanceTurnover::sum($accounts);
        LedgerAmount::assertRange($amounts->opening);
        LedgerAmount::assertRange($amounts->closing);
        $started = (bool) $statement['accounting_started'];
        $found = $started && [] !== $ids
            ? $this->moves($companyId, $ids, $amounts->opening, (string) $statement['effective_from'], $period->to, $filters, $page)
            : ['moves' => 0, 'counts' => ['all' => 0, 'increase' => 0, 'decrease' => 0], 'total' => 0, 'found' => '0', 'page' => 1, 'rows' => []];
        $currency = $book['currency'] ?? null;

        return new BalanceCardView(
            CashPostingSettings::today(),
            $period->from,
            $period->to,
            $statement['effective_from'],
            $currency,
            null === $currency ? 2 : Currencies::getFractionDigits($currency),
            (bool) ($book['initialized'] ?? false),
            $book['start_date'] ?? null,
            $started,
            $canManage,
            $amounts,
            array_map(static fn (array $row): BalanceCardAccount => new BalanceCardAccount((string) $row['id'], (string) $row['name'], (bool) $row['is_archived'], BalanceTurnover::sum([$row])), $accounts),
            $found['moves'],
            $found['counts'],
            $found['total'],
            $found['found'],
            $found['page'],
            self::PER_PAGE,
            $found['rows'],
        );
    }

    /**
     * Остаток считается по всем движениям периода и только потом применяется отбор.
     * Страница за концом списка — последняя существующая.
     *
     * @param list<string> $accounts
     * @param Filters $filters
     *
     * @return array{moves: int, counts: array{all: int, increase: int, decrease: int}, total: int, found: string, page: int, rows: list<BalanceCardMove>}
     */
    private function moves(string $companyId, array $accounts, string $opening, string $from, string $to, array $filters, int $page): array
    {
        $params = ['company' => $companyId, 'accounts' => $accounts, 'from' => $from, 'to' => $to];
        $types = ['accounts' => ArrayParameterType::STRING];
        $where = 'TRUE';
        if ('' !== $filters['account_id']) {
            $where .= ' AND e.account_id=:account';
            $params['account'] = $filters['account_id'];
        }
        $search = trim($filters['search']);
        if ('' !== $search) {
            $where .= <<<'SQL'
 AND (e.number::text=:number OR e.reason ILIKE :term OR (e.document_id,NOT e.is_left) IN (
  SELECT l.operation_id,(c.type='asset')=(l.direction='increase')
  FROM balance_operation_lines l JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id
  WHERE l.company_id=:company AND a.name ILIKE :term))
SQL;
            $params['number'] = (string) preg_replace('/^№\s*/u', '', $search);
            $params['term'] = '%'.addcslashes($search, '\\%_').'%';
        }
        // Левая сторона документа: «актив, увеличение» и «пассив, уменьшение».
        $entries = <<<'SQL'
WITH entries AS (
 SELECT l.id,o.id AS document_id,o.number,o.kind,o.operation_date,o.posting_sequence,o.reason,o.request_key,o.original_operation_id,l.account_id,a.name AS account_name,l.direction,
  (c.type='asset')=(l.direction='increase') AS is_left,CASE WHEN l.direction='increase' THEN l.amount::numeric ELSE -l.amount::numeric END AS change
 FROM balance_operations o
 JOIN balance_operation_lines l ON l.company_id=o.company_id AND l.operation_id=o.id
 JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id
 JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id
 WHERE o.company_id=:company AND o.status='posted' AND o.kind<>'opening' AND o.operation_date BETWEEN :from AND :to AND l.account_id IN (:accounts)
)
SQL;
        $sums = $this->db->fetchAssociative($entries.<<<SQL
 SELECT COUNT(*) AS moves,COUNT(*) FILTER (WHERE hit) AS "all",COUNT(*) FILTER (WHERE hit AND direction='increase') AS increase,COUNT(*) FILTER (WHERE hit AND direction='decrease') AS decrease,
  COALESCE(SUM(change) FILTER (WHERE hit AND direction='increase'),0)::text AS sum_increase,COALESCE(SUM(change) FILTER (WHERE hit AND direction='decrease'),0)::text AS sum_decrease
 FROM (SELECT e.direction,e.change,($where) AS hit FROM entries e) selected
SQL, $params, $types);
        \assert(false !== $sums);
        $counts = ['all' => (int) $sums['all'], 'increase' => (int) $sums['increase'], 'decrease' => (int) $sums['decrease']];
        $direction = $filters['direction'];
        $total = $counts['' === $direction ? 'all' : $direction];
        $found = '' === $direction ? bcadd((string) $sums['sum_increase'], (string) $sums['sum_decrease'], 0) : (string) $sums['sum_'.$direction];
        $page = max(1, min($page, (int) ceil($total / self::PER_PAGE)));
        if ('' !== $direction) {
            $where .= ' AND e.direction=:direction';
            $params['direction'] = $direction;
        }
        $rows = $this->db->fetchAllAssociative($entries.<<<SQL
, running AS (
 SELECT document_id,CAST(:opening AS numeric)+SUM(SUM(change)) OVER (ORDER BY operation_date,posting_sequence ROWS UNBOUNDED PRECEDING) AS balance
 FROM entries GROUP BY document_id,operation_date,posting_sequence
)
SELECT e.id,e.document_id,e.number,e.kind,e.operation_date,e.reason,e.request_key LIKE 'cash:%' AS from_cash,e.request_key LIKE 'accrual:%' AS from_accrual,b.id AS original_id,b.number AS original_number,e.account_name,e.is_left,e.change::text AS change,r.balance::text AS balance
FROM entries e JOIN running r ON r.document_id=e.document_id LEFT JOIN balance_operations b ON b.company_id=:company AND b.id=e.original_operation_id
WHERE $where
ORDER BY e.operation_date DESC,e.posting_sequence DESC,e.id DESC
SQL.' LIMIT '.self::PER_PAGE.' OFFSET '.(($page - 1) * self::PER_PAGE), $params + ['opening' => $opening], $types);
        $sides = $this->sides($companyId, array_values(array_unique(array_map(strval(...), array_column($rows, 'document_id')))));

        return [
            'moves' => (int) $sums['moves'],
            'counts' => $counts,
            'total' => $total,
            'found' => $found,
            'page' => $page,
            'rows' => array_map(static function (array $row) use ($sides): BalanceCardMove {
                LedgerAmount::assertRange((string) $row['balance']);

                return BalanceCardMove::of($row, $sides[(string) $row['document_id']][$row['is_left'] ? 'right' : 'left'] ?? ['names' => [], 'total' => 0]);
            }, $rows),
        ];
    }

    /**
     * Счета обеих сторон документов страницы — одним запросом. Счёт в документе не повторяется (unique).
     *
     * @param list<string> $documents
     *
     * @return array<string, array<string, array{names: list<string>, total: int}>> по документу и стороне `left|right`
     */
    private function sides(string $companyId, array $documents): array
    {
        if ([] === $documents) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
SELECT operation_id,side,name,total FROM (
 SELECT operation_id,side,name,ROW_NUMBER() OVER (PARTITION BY operation_id,side ORDER BY id) AS n,COUNT(*) OVER (PARTITION BY operation_id,side) AS total FROM (
  SELECT l.id,l.operation_id,a.name,CASE WHEN (c.type='asset')=(l.direction='increase') THEN 'left' ELSE 'right' END AS side
  FROM balance_operation_lines l
  JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id
  JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id
  WHERE l.company_id=:company AND l.operation_id IN (:ids)
 ) line
) numbered WHERE n<=:shown ORDER BY operation_id,side,n
SQL, ['company' => $companyId, 'ids' => $documents, 'shown' => self::COUNTERPARTS], ['ids' => ArrayParameterType::STRING]);
        $sides = [];
        foreach ($rows as $row) {
            $side = $sides[(string) $row['operation_id']][(string) $row['side']] ?? ['names' => [], 'total' => (int) $row['total']];
            $side['names'][] = (string) $row['name'];
            $sides[(string) $row['operation_id']][(string) $row['side']] = $side;
        }

        return $sides;
    }
}
