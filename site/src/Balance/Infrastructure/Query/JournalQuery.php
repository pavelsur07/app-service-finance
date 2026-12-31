<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Query;

use App\Balance\Exception\BalanceLedgerException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

/** Список «Документы баланса»: отбор, счётчики вкладок, счета и сумма документа для показа. */
final readonly class JournalQuery
{
    public const int PER_PAGE = 50;
    /** Строк документа в списке; остальные — числом. */
    private const int LINES = 3;
    private const array CHOICES = [
        'status' => ['draft', 'posted'],
        'kind' => ['opening', 'operation', 'correction', 'reversal'],
        'source' => ['cash', 'other'],
    ];

    public function __construct(private Connection $db, private LedgerQuery $ledger)
    {
    }

    /** @return list<string> кто создавал документы компании, включая бывших участников */
    public function authors(string $companyId): array
    {
        return $this->db->fetchFirstColumn('SELECT DISTINCT author_id FROM balance_operations WHERE company_id=? ORDER BY author_id', [$companyId]);
    }

    /**
     * Порядок: дата по убыванию, внутри дня — черновики, последние проведённые, начальные остатки.
     * Счётчики вкладок считаются по остальным фильтрам. Страница за концом списка — последняя существующая.
     *
     * @param array<string, string> $filters
     *
     * @return array{counts: array{all: int, draft: int, posted: int}, total: int, page: int, items: list<array<string, mixed>>}
     */
    public function page(string $companyId, array $filters = [], int $page = 1): array
    {
        $filters = array_filter($filters, static fn (string $value): bool => '' !== $value);
        foreach (self::CHOICES as $key => $allowed) {
            if (isset($filters[$key]) && !in_array($filters[$key], $allowed, true)) {
                throw new BalanceLedgerException('Неизвестное значение фильтра.');
            }
        }
        $status = $filters['status'] ?? null;
        [$where, $params] = $this->conditions($companyId, $filters);

        return $this->ledger->snapshot(function () use ($companyId, $where, $params, $status, $page): array {
            $row = $this->db->fetchAssociative("SELECT COUNT(*) AS total,COUNT(*) FILTER (WHERE o.status='draft') AS draft,COUNT(*) FILTER (WHERE o.status='posted') AS posted FROM balance_operations o WHERE ".$where, $params);
            $counts = ['all' => (int) ($row['total'] ?? 0), 'draft' => (int) ($row['draft'] ?? 0), 'posted' => (int) ($row['posted'] ?? 0)];
            $total = $counts[$status ?? 'all'];
            $page = max(1, min($page, (int) ceil($total / self::PER_PAGE)));
            if (null !== $status) {
                $where .= ' AND o.status=:status';
                $params['status'] = $status;
            }
            $items = $this->db->fetchAllAssociative(<<<SQL
SELECT o.id,o.number,o.kind,o.operation_date,o.status,o.reason,o.author_id,o.version,o.request_key,
 b.id AS original_id,b.number AS original_number,r.id AS reversal_id,r.number AS reversal_number,COALESCE(r.status='posted',false) AS is_reversed
FROM balance_operations o
LEFT JOIN balance_operations b ON b.company_id=o.company_id AND b.id=o.original_operation_id
LEFT JOIN balance_operations r ON r.company_id=o.company_id AND r.original_operation_id=o.id AND r.kind='reversal'
WHERE $where
ORDER BY o.operation_date DESC,CASE WHEN o.status='draft' THEN 0 WHEN o.kind='opening' THEN 2 ELSE 1 END,o.posting_sequence DESC NULLS LAST,o.number DESC
SQL.' LIMIT '.self::PER_PAGE.' OFFSET '.(($page - 1) * self::PER_PAGE), $params);
            $lines = $this->lines($companyId, array_column($items, 'id'));
            foreach ($items as &$item) {
                $item += $lines[$item['id']] ?? ['accounts' => [], 'line_count' => 0, 'left_sum' => '0', 'right_sum' => '0'];
            }
            unset($item);

            return ['counts' => $counts, 'total' => $total, 'page' => $page, 'items' => $items];
        });
    }

    /**
     * @param array<string, string> $filters
     *
     * @return array{string, array<string, string>}
     */
    private function conditions(string $companyId, array $filters): array
    {
        $where = 'o.company_id=:company';
        $params = ['company' => $companyId];
        if (isset($filters['kind'])) {
            $where .= ' AND o.kind=:kind';
            $params['kind'] = $filters['kind'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $operator) {
            if (isset($filters[$key])) {
                LedgerQuery::date($filters[$key]);
                $where .= ' AND o.operation_date'.$operator.':'.$key;
                $params[$key] = $filters[$key];
            }
        }
        foreach (['author_id' => ' AND o.author_id=:author_id', 'account_id' => ' AND EXISTS (SELECT 1 FROM balance_operation_lines l WHERE l.company_id=o.company_id AND l.operation_id=o.id AND l.account_id=:account_id)'] as $key => $condition) {
            if (isset($filters[$key])) {
                if (!Uuid::isValid($filters[$key])) {
                    throw new BalanceLedgerException('Некорректный идентификатор в фильтре.');
                }
                $where .= $condition;
                $params[$key] = $filters[$key];
            }
        }
        if (isset($filters['source'])) {
            $where .= ' AND o.request_key '.('cash' === $filters['source'] ? '' : 'NOT ')."LIKE 'cash:%'";
        }
        $search = trim($filters['search'] ?? '');
        if ('' !== $search) {
            $where .= ' AND (o.number::text=:number OR o.reason ILIKE :term)';
            $params['number'] = (string) preg_replace('/^№\s*/u', '', $search);
            $params['term'] = '%'.addcslashes($search, '\\%_').'%';
        }

        return [$where, $params];
    }

    /**
     * Первые счета, число строк и обе стороны документов страницы — одним запросом.
     * Левая сторона: «актив, увеличение» и «пассив, уменьшение»; у сходящегося документа стороны равны.
     *
     * @param list<string> $ids
     *
     * @return array<string, array{accounts: list<array{name: string, direction: string}>, line_count: int, left_sum: string, right_sum: string}>
     */
    private function lines(string $companyId, array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
SELECT operation_id,name,direction,line_count,left_sum::text AS left_sum,right_sum::text AS right_sum FROM (
 SELECT l.operation_id,a.name,l.direction,ROW_NUMBER() OVER (PARTITION BY l.operation_id ORDER BY l.id) AS n,COUNT(*) OVER document AS line_count,
  COALESCE(SUM(l.amount::numeric) FILTER (WHERE (c.type='asset')=(l.direction='increase')) OVER document,0) AS left_sum,
  COALESCE(SUM(l.amount::numeric) FILTER (WHERE (c.type='asset')<>(l.direction='increase')) OVER document,0) AS right_sum
 FROM balance_operation_lines l
 JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id
 JOIN balance_articles c ON c.company_id=a.company_id AND c.id=a.article_id
 WHERE l.company_id=:company AND l.operation_id IN (:ids)
 WINDOW document AS (PARTITION BY l.operation_id)
) line WHERE n<=:shown ORDER BY operation_id,n
SQL, ['company' => $companyId, 'ids' => $ids, 'shown' => self::LINES], ['ids' => ArrayParameterType::STRING]);
        $result = [];
        foreach ($rows as $row) {
            $id = (string) $row['operation_id'];
            $result[$id] ??= ['accounts' => [], 'line_count' => (int) $row['line_count'], 'left_sum' => (string) $row['left_sum'], 'right_sum' => (string) $row['right_sum']];
            $result[$id]['accounts'][] = ['name' => (string) $row['name'], 'direction' => (string) $row['direction']];
        }

        return $result;
    }
}
