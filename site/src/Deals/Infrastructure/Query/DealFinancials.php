<?php

declare(strict_types=1);

namespace App\Deals\Infrastructure\Query;

use App\Company\Facade\CounterpartyFacade;
use App\Deals\Api\Request\FinancialsRequest;
use App\Deals\Exception\ValidationFailed;
use Doctrine\DBAL\Connection;

final readonly class DealFinancials
{
    public function __construct(private Connection $db, private CounterpartyFacade $parties, private \App\Deals\Service\DealPlanning $planning)
    {
    }

    /** @return array<string,mixed> */
    public function report(string $companyId, FinancialsRequest $request, ?string $dealId = null): array
    {
        $asOf = $request->asOf ?? (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d');
        $from = $request->from ?? '0001-01-01';
        if ($from > $asOf) {
            throw new ValidationFailed('Начало периода позже окончания.');
        }
        $where = match ($request->filter) {
            'paid' => 'received >= gross AND gross > 0',
            'unpaid' => 'received = 0',
            'partial' => 'received > 0 AND received < gross',
            'advance' => 'advance > 0',
            'debt' => 'debt > 0',
            'overdue' => 'overdue > 0',
            'loss' => 'profit < 0',
            'overrun' => 'cost > planned',
            'missing' => "sale IS NULL AND status='confirmed'",
            'posted' => 'revenue > 0',
            'review' => 'preliminary OR overdue > 0 OR planned IS NULL OR missing_vat_terms OR possible_duplicate OR date_difference',
            default => 'true',
        };
        $sql = <<<'SQL'
            WITH target AS (
                SELECT d.id,d.number,d.title,d.counterparty_id,d.status,d.total_amount AS gross,d.total_direct_cost,
                    t.contract_number,t.manager_id,t.project_id
                FROM deals d LEFT JOIN deal_terms t ON t.company_id=d.company_id AND t.deal_id=d.id
                WHERE d.company_id=:company AND ((CAST(:deal AS uuid) IS NULL AND d.status='confirmed') OR d.id=:deal)
                    AND (CAST(:party AS uuid) IS NULL OR d.counterparty_id=:party)
                    AND (CAST(:manager AS uuid) IS NULL OR t.manager_id=:manager)
                    AND (CAST(:project AS uuid) IS NULL OR t.project_id=:project)
                    AND (:rate='' OR EXISTS (SELECT 1 FROM deal_items i WHERE i.deal_id=d.id AND CASE WHEN i.vat_amount IS NULL THEN 'unknown' ELSE coalesce(i.vat_rate::text,'exempt') END=:rate))
                    AND strpos(lower(concat_ws(' ',d.number,d.title,t.contract_number)),lower(:q))>0
            ), payments AS (
                SELECT p.deal_id,sum(p.gross) AS received,sum(p.gross) FILTER (WHERE paid_at>=:start) AS inflow,
                    sum(advance_vat) FILTER (WHERE paid_at>=:start) AS advance_vat
                FROM deal_payments p JOIN target d ON d.id=p.deal_id
                WHERE p.company_id=:company AND detached_at IS NULL AND paid_at<=:day GROUP BY p.deal_id
            ), sales AS (
                SELECT s.*, CASE WHEN s.cancelled_at IS NOT NULL THEN greatest(s.recognized_at,max(o.effective_at)) END AS reversed,
                    coalesce(sum(o.gross) FILTER (WHERE o.reversed_at IS NULL AND o.effective_at<=:day),0) AS applied,
                    sum(o.vat) FILTER (WHERE o.reversed_at IS NULL AND o.effective_at BETWEEN :start AND :day) AS offset_vat
                FROM deal_sales s JOIN target d ON d.id=s.deal_id
                LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id
                WHERE s.company_id=:company GROUP BY s.id
            ), balances AS (
                SELECT deal_id,sum(gross-applied) AS debt,sum(gross-applied) FILTER (WHERE due_date<:day) AS overdue,
                    sum(applied) AS applied,sum(offset_vat) AS offset_vat
                FROM sales WHERE recognized_at<=:day AND (reversed IS NULL OR reversed>:day) GROUP BY deal_id
            ), allocated AS (
                SELECT a.deal_id,sum(a.amount) AS allocated_cost,
                    sum(a.amount) FILTER (WHERE a.incurred_on BETWEEN :start AND :day) AS source_cost,
                    bool_or(a.incurred_on<>s.recognized_at) AS date_difference
                FROM deal_cost_allocations a JOIN target d ON d.id=a.deal_id
                LEFT JOIN sales s ON s.deal_id=d.id AND s.cancelled_at IS NULL
                WHERE a.company_id=:company AND a.detached_at IS NULL GROUP BY a.deal_id
            ), costs AS (
                SELECT c.deal_id,sum(input_vat) AS input_vat,sum(deductible_vat) AS deductible,
                    sum(input_vat) FILTER (WHERE deductible_vat IS NULL) AS pending_vat,
                    count(*)>count(DISTINCT (charge_type_id,recognized_at,amount)) AS possible_duplicate,
                    bool_or(input_vat IS NULL OR (input_vat>0 AND deductible_vat IS NULL)) AS preliminary
                FROM deal_charges c JOIN target d ON d.id=c.deal_id GROUP BY c.deal_id
            ), estimate AS (
                SELECT i.deal_id,CASE WHEN count(*)=count(planned_cost) THEN sum(planned_cost) END AS planned,
                    CASE WHEN count(*)=count(vat_amount) THEN sum(vat_amount) END AS planned_vat
                FROM deal_items i JOIN target d ON d.id=i.deal_id GROUP BY i.deal_id
            ), facts AS (
                SELECT d.*,CASE WHEN s.recognized_at<=:day THEN s.id END AS sale,s.recognized_at,s.due_date,s.finance_id,s.cost_document_id,
                    coalesce(a.allocated_cost,0.00) AS allocated_cost, coalesce(a.source_cost,0.00) AS source_cost, coalesce(a.date_difference,false) AS date_difference,
                    coalesce(p.received,0.00) AS received,coalesce(p.inflow,0.00) AS inflow,coalesce(p.advance_vat,0.00) AS advance_vat,
                    coalesce(p.received,0.00)-coalesce(b.applied,0.00) AS advance,
                    coalesce(b.debt,0.00) AS debt,coalesce(b.overdue,0.00) AS overdue,coalesce(b.offset_vat,0.00) AS offset_vat,
                    e.planned,e.planned_vat,coalesce(c.preliminary,a.deal_id IS NULL) AS preliminary,
                    coalesce(c.pending_vat,0.00) AS pending_vat,coalesce(c.possible_duplicate,false) AS possible_duplicate,
                    e.planned_vat IS NULL AS missing_vat_terms,
                    CASE WHEN s.recognized_at BETWEEN :start AND :day THEN s.gross-s.vat ELSE 0.00 END AS revenue,
                    CASE WHEN s.recognized_at BETWEEN :start AND :day THEN d.total_direct_cost+coalesce(a.allocated_cost,0.00) ELSE 0.00 END AS cost,
                    CASE WHEN s.recognized_at BETWEEN :start AND :day THEN coalesce(c.input_vat,0.00) ELSE 0.00 END AS input_vat,
                    CASE WHEN s.recognized_at BETWEEN :start AND :day THEN coalesce(c.deductible,0.00) ELSE 0.00 END AS deductible,
                    CASE WHEN s.tax_date BETWEEN :start AND :day THEN s.vat ELSE 0.00 END AS vat
                FROM target d LEFT JOIN sales s ON s.deal_id=d.id AND s.cancelled_at IS NULL
                LEFT JOIN payments p ON p.deal_id=d.id LEFT JOIN balances b ON b.deal_id=d.id
                LEFT JOIN allocated a ON a.deal_id=d.id LEFT JOIN costs c ON c.deal_id=d.id LEFT JOIN estimate e ON e.deal_id=d.id
            ), result AS (
                SELECT *,revenue-cost AS profit,
                    CASE WHEN recognized_at BETWEEN :start AND :day THEN cost-planned END AS cost_variance,
                    CASE WHEN recognized_at BETWEEN :start AND :day THEN revenue-cost-(gross-planned_vat-planned) END AS profit_variance,
                    greatest(0.00,gross-received) AS remaining,
                    gross-planned_vat AS planned_revenue,gross-planned_vat-total_direct_cost-allocated_cost AS estimated_profit,gross-planned_vat-planned AS planned_profit FROM facts
            ), filtered AS (SELECT * FROM result WHERE %s), ranked AS (
            SELECT *,row_number() OVER(ORDER BY number,id) AS rn,round(100*profit/nullif(revenue,0),2) AS "marginPercent",
                count(*) OVER() AS count_all,sum(revenue) OVER() AS total_revenue,sum(profit) OVER() AS total_profit,
                sum(debt) OVER() AS total_debt,sum(advance) OVER() AS total_advance,sum(inflow) OVER() AS total_inflow,
                sum(gross) OVER() AS total_gross,sum(vat) OVER() AS total_vat,sum(cost) OVER() AS total_cost,
                round(100*sum(profit) OVER()/nullif(sum(revenue) OVER(),0),2) AS total_margin
            FROM filtered) SELECT * FROM ranked WHERE (rn>:off AND rn<=:last) OR (rn=1 AND count_all<=:off) ORDER BY rn
            SQL;
        $rows = $this->db->fetchAllAssociative(sprintf($sql, $where), [
            'company' => $companyId, 'deal' => $dealId, 'day' => $asOf, 'start' => $from,
            'party' => $request->party, 'manager' => $request->manager, 'project' => $request->project,
            'rate' => $request->rate,
            'q' => trim($request->q), 'last' => $request->page * $request->limit, 'off' => ($request->page - 1) * $request->limit,
        ]);
        $first = $rows[0] ?? [];
        if (($first['count_all'] ?? 0) <= ($request->page - 1) * $request->limit) {
            $rows = [];
        }
        $labels = $this->parties->getLabelsByIds($companyId, array_values(array_filter(array_column($rows, 'counterparty_id'))));
        $totals = [];
        foreach (['revenue', 'profit', 'debt', 'advance', 'inflow', 'gross', 'vat', 'cost', 'margin'] as $name) {
            $totals[$name] = $first['total_'.$name] ?? ('margin' === $name ? null : '0.00');
        }
        foreach ($rows as &$row) {
            $row['customer'] = $labels[$row['counterparty_id']] ?? null;
            unset($row['count_all'],$row['rn']);
            foreach (array_keys($totals) as $key) {
                unset($row['total_'.$key]);
            }
        }
        unset($row);

        return ['asOf' => $asOf, 'items' => $rows, 'total' => (int) ($first['count_all'] ?? 0), 'totals' => $totals];
    }

    /** @return array<string,mixed> */
    public function card(string $companyId, string $dealId, FinancialsRequest $request): array
    {
        $data = $this->report($companyId, new FinancialsRequest($request->asOf, $request->from), $dealId);
        $args = [$companyId, $dealId];
        $sales = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT s.id,s.kind,s.number,s.signed_at,s.recognized_at,s.tax_date,s.due_date,s.gross,s.vat,s.finance_id,s.cost_document_id,
                s.cancelled_at,s.cancellation_reason,
                CASE WHEN s.cancelled_at IS NOT NULL THEN greatest(s.recognized_at,max(o.effective_at)) END AS "debtCancelledOn"
            FROM deal_sales s LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id
            WHERE s.company_id=? AND s.deal_id=? GROUP BY s.id ORDER BY s.created_at DESC
            SQL, $args);
        $payments = $this->db->fetchAllAssociative('SELECT id,cash_id,paid_at,gross,advance_vat,detached_at,detach_reason FROM deal_payments WHERE company_id=? AND deal_id=? ORDER BY paid_at,created_at', $args);

        $allocations = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT a.id,a.operation_id,a.document_id,a.number,a.category,a.supplier,a.amount,a.incurred_on,a.detached_at,a.reason,
                CASE WHEN a.detached_at IS NULL THEN s.recognized_at END AS recognized_on
            FROM deal_cost_allocations a LEFT JOIN deal_sales s ON s.company_id=a.company_id AND s.deal_id=a.deal_id AND s.cancelled_at IS NULL
            WHERE a.company_id=? AND a.deal_id=? ORDER BY a.created_at,a.id
            SQL, $args);

        return ['allocations' => $allocations, 'schedule' => $this->planning->schedule($companyId, $dealId), 'summary' => $data['items'][0] ?? null, 'sales' => $sales, 'payments' => $payments, 'terms' => $this->db->fetchAssociative('SELECT * FROM deal_terms WHERE company_id=? AND deal_id=?', $args) ?: null];
    }
}
