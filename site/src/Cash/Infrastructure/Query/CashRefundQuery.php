<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * @phpstan-type Candidate array{id:string,day:string,amount:string,available:string,account:string,category:?string,description:?string,version:string}
 * @phpstan-type Link array{original_id:string,refund_id:string,day:string,amount:string,original_amount:string,remaining:string,locked:bool,decision:?string,protected:bool}
 */
final readonly class CashRefundQuery
{
    public const PAGE_SIZE = 30;

    private const PROTECTED_PAIR = <<<'SQL'
        (pl.refund_id IS NOT NULL OR EXISTS (
            SELECT 1 FROM documents d
            JOIN document_operations o ON o.document_id = d.id AND o.amount > 0
            JOIN pl_categories pc ON pc.id = o.category_id AND pc.company_id = d.company_id
            JOIN cash_transaction ct ON ct.id = l.refund_id AND ct.company_id = l.company_id
            WHERE d.company_id = l.company_id AND d.cash_transaction_id = l.refund_id
              AND d.deleted_at IS NULL AND d.status = 'ACTIVE' AND d.type <> 'marketplace_pl'
              AND ((ct.direction = 'INFLOW' AND pc.flow = 'EXPENSE') OR (ct.direction = 'OUTFLOW' AND pc.flow = 'INCOME'))
        ))
        SQL;

    public function __construct(private Connection $db)
    {
    }

    public function hasPlProtection(string $companyId, string $transactionId): bool
    {
        $protected = self::PROTECTED_PAIR;

        return (bool) $this->db->fetchOne(<<<SQL
            SELECT 1 FROM cash_refund l
            LEFT JOIN cash_refund_pl pl ON pl.company_id = l.company_id AND pl.refund_id = l.refund_id
            WHERE l.company_id = :company AND :id IN (l.original_id, l.refund_id) AND $protected
            SQL, ['company' => $companyId, 'id' => $transactionId]);
    }

    /**
     * @phpstan-impure
     *
     * @return list<Candidate>
     */
    public function candidates(string $companyId, string $refundId, ?string $originalId = null, int $page = 1): array
    {
        $params = [
            'company' => $companyId,
            'refund' => $refundId,
            'limit' => self::PAGE_SIZE + 1,
            'offset' => (max(1, min($page, 2147483647)) - 1) * self::PAGE_SIZE,
        ];
        $filter = '';
        if (null !== $originalId) {
            $filter = 'AND p.id = :original';
            $params['original'] = $originalId;
        }

        /** @var list<Candidate> $rows */
        $rows = $this->db->fetchAllAssociative(<<<SQL
            SELECT p.id, p.occurred_at::date AS day, p.amount, p.amount - used.total AS available,
                   a.name AS account, parts.category, p.description,
                   encode(sha256(convert_to(jsonb_build_array(
                       r.amount, p.amount, used.total, r.currency, p.counterparty_id, r.direction,
                       r.occurred_at, p.occurred_at, r.money_account_id, p.money_account_id,
                       parts.snapshot, r.description, p.description
                   )::text, 'UTF8')), 'hex') AS version
            FROM cash_transaction r
            JOIN companies c ON c.id = r.company_id
            JOIN cash_transaction p ON p.company_id = r.company_id AND p.counterparty_id = r.counterparty_id
                AND p.currency = r.currency AND p.direction <> r.direction AND p.occurred_at::date <= r.occurred_at::date
            JOIN money_account a ON a.company_id = p.company_id AND a.id = p.money_account_id
            CROSS JOIN LATERAL (
                SELECT string_agg(f.name, ', ' ORDER BY f.name) FILTER (WHERE s.cash_transaction_id = p.id) AS category,
                       jsonb_agg(jsonb_build_array(s.cash_transaction_id, s.cashflow_category_id, s.amount)
                           ORDER BY s.cash_transaction_id, s.cashflow_category_id) AS snapshot
                FROM cash_transaction_split s
                JOIN cashflow_categories f ON f.company_id = s.company_id AND f.id = s.cashflow_category_id
                WHERE s.company_id = p.company_id AND s.cash_transaction_id IN (p.id, r.id)
            ) parts
            CROSS JOIN LATERAL (
                SELECT COALESCE(SUM(t.amount), 0) AS total FROM cash_refund l
                JOIN cash_transaction t ON t.company_id = l.company_id AND t.id = l.refund_id
                WHERE l.company_id = p.company_id AND l.original_id = p.id
            ) used
            WHERE r.company_id = :company AND r.id = :refund $filter
              AND r.deleted_at IS NULL AND p.deleted_at IS NULL AND NOT r.is_transfer AND NOT p.is_transfer
              AND r.amount > 0 AND p.amount - used.total >= r.amount
              AND (c.finance_lock_before IS NULL OR p.occurred_at::date >= c.finance_lock_before::date)
              AND NOT EXISTS (SELECT 1 FROM cash_transfer tr WHERE tr.company_id = r.company_id
                  AND (tr.source_transaction_id IN (r.id,p.id) OR tr.target_transaction_id IN (r.id,p.id)))
              AND NOT EXISTS (SELECT 1 FROM cash_refund l WHERE l.company_id = r.company_id
                  AND (l.refund_id IN (r.id,p.id) OR l.original_id = r.id))
            ORDER BY (p.amount - used.total = r.amount) DESC, p.occurred_at DESC, p.id
            LIMIT :limit OFFSET :offset
            SQL, $params);

        return $rows;
    }

    /**
     * @phpstan-impure
     *
     * @return list<Link>
     */
    public function links(string $companyId, string $id): array
    {
        $protected = self::PROTECTED_PAIR;
        /** @var list<Link> $rows */
        $rows = $this->db->fetchAllAssociative(<<<SQL
            SELECT l.original_id, l.refund_id, p.amount AS original_amount,
                   p.amount - SUM(r.amount) OVER (PARTITION BY p.id) AS remaining,
                   COALESCE(p.occurred_at < c.finance_lock_before, false) AS locked,
                   pl.decision, $protected AS protected,
                   CASE WHEN p.id = :id THEN r.occurred_at ELSE p.occurred_at END::date AS day, r.amount
            FROM cash_refund l
            LEFT JOIN cash_refund_pl pl ON pl.company_id = l.company_id AND pl.refund_id = l.refund_id
            JOIN companies c ON c.id = l.company_id
            JOIN cash_transaction p ON p.company_id = l.company_id AND p.id = l.original_id
            JOIN cash_transaction r ON r.company_id = l.company_id AND r.id = l.refund_id
            WHERE l.company_id = :company AND (l.original_id = :id OR l.refund_id = :id)
            ORDER BY r.occurred_at, r.id
            SQL, ['company' => $companyId, 'id' => $id]);

        return $rows;
    }

    /**
     * Связи возвратов по операциям: «исходная → возврат».
     *
     * @param list<string> $ids
     *
     * @return array<string, list<string>>
     */
    public function pairs(string $companyId, array $ids): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT original_id, refund_id FROM cash_refund WHERE company_id = :company AND (original_id IN (:ids) OR refund_id IN (:ids)) ORDER BY refund_id',
            ['company' => $companyId, 'ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );
        $pairs = [];
        foreach ($rows as $row) {
            foreach ([(string) $row['original_id'], (string) $row['refund_id']] as $id) {
                $pairs[$id][] = 'refund:'.$row['original_id'].':'.$row['refund_id'];
            }
        }

        return $pairs;
    }

    /**
     * Фильтруем только операции страницы. Все связанные возвраты участвуют в сумме и решении.
     *
     * @param list<string> $ids
     *
     * @return array<string, array{status:string, decision:string}>
     */
    public function summaries(string $companyId, array $ids): array
    {
        /** @var array<string, array{status:string, decision:string}> $rows */
        $rows = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT t.id,
                   CASE WHEN bool_or(t.id = l.refund_id) THEN 'refund'
                        WHEN SUM(r.amount) = t.amount THEN 'full' ELSE 'partial' END AS status,
                   CASE WHEN bool_or(pl.decision IS NULL) THEN 'pending'
                        WHEN COUNT(DISTINCT pl.decision) > 1 THEN 'mixed' ELSE MIN(pl.decision) END AS decision
            FROM cash_transaction t
            JOIN cash_refund l ON l.company_id = t.company_id AND t.id IN (l.original_id, l.refund_id)
            JOIN cash_transaction r ON r.company_id = t.company_id AND r.id = l.refund_id
            LEFT JOIN cash_refund_pl pl ON pl.company_id = l.company_id AND pl.refund_id = l.refund_id
            WHERE t.company_id = :company AND t.id IN (:ids)
            GROUP BY t.id
            SQL, ['company' => $companyId, 'ids' => $ids], ['ids' => ArrayParameterType::STRING]);

        return $rows;
    }
}
