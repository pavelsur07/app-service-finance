<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\MonthEvidence;
use Doctrine\DBAL\Connection;

final readonly class MonthFillQuery
{
    public function __construct(private Connection $db)
    {
    }

    public function evidence(string $companyId, \DateTimeImmutable $today, \DateTimeImmutable $month, \DateTimeImmutable $end): MonthEvidence
    {
        $cut = $today->modify('first day of this month');
        $params = ['company' => $companyId, 'month' => $month->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
        $facts = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT t.occurred_at AS date, t.direction AS type, a.id AS account, t.currency,
                   c.id AS category, c.name AS article, cp.id AS counterparty, cp.name AS party,
                   CASE WHEN cp.id IS NULL THEN t.description END AS purpose, sum(s.amount) AS amount
            FROM cash_transaction t
            JOIN cash_transaction_split s ON s.company_id=t.company_id AND s.cash_transaction_id=t.id
            JOIN cashflow_categories c ON c.company_id=t.company_id AND c.id=s.cashflow_category_id
            JOIN money_account a ON a.company_id=t.company_id AND a.id=t.money_account_id AND a.currency=t.currency
            LEFT JOIN counterparty cp ON cp.company_id=t.company_id AND cp.id=t.counterparty_id
            WHERE t.company_id=:company AND t.deleted_at IS NULL AND NOT t.is_transfer
              AND ((t.occurred_at>=:start AND t.occurred_at<:cut) OR t.occurred_at BETWEEN :month AND :end)
              AND c.status='active' AND NOT c.is_system AND c.flow_kind<>'TECHNICAL'
              AND c.system_code IS DISTINCT FROM 'CF_UNALLOC'
              AND (t.counterparty_id IS NULL OR (cp.id IS NOT NULL AND NOT cp.is_archived))
            GROUP BY t.id, a.id, c.id, cp.id
            HAVING SUM(s.amount)>0
            ORDER BY t.occurred_at,t.id,c.id
            SQL, $params + ['start' => $cut->modify('-6 months')->format('Y-m-d'), 'cut' => $cut->format('Y-m-d')]);
        $occupied = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT p.id, p.comment AS purpose, p.type, p.amount, p.cashflow_category_id AS category, p.counterparty_id AS counterparty,
                   coalesce(a.currency,p.currency,'RUB') AS currency, p.expected_at AS date, p.document_date AS original,
                   p.original_date AS occurrence, p.autofill_key AS key, p.status, p.recurrence_rule_id AS series,
                   h.old_date AS moved
            FROM payment_plan p
            LEFT JOIN money_account a ON a.company_id=p.company_id AND a.id=p.money_account_id
            LEFT JOIN payment_plan_change h ON h.company_id=p.company_id AND h.plan_id=p.id AND NOT h.undone
                AND h.old_date BETWEEN :month AND :end
            WHERE p.company_id=:company AND p.type<>'TRANSFER'
              AND (p.expected_at BETWEEN :month AND :end OR p.document_date BETWEEN :month AND :end
                OR p.original_date BETWEEN :month AND :end OR h.plan_id IS NOT NULL)
            ORDER BY p.id
            SQL, $params);
        $history = [];
        foreach ($facts as $row) {
            if ($row['date'] < $params['month']) {
                $history[] = $row;
            } else {
                $occupied[] = $row + ['status' => 'FACT'];
            }
        }

        return new MonthEvidence($history, $occupied);
    }
}
