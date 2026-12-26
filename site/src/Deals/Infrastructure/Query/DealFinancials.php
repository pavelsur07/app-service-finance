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
            'paid' => 'received-unallocated >= gross AND gross > 0',
            'unpaid' => 'received = unallocated',
            'partial' => 'received > unallocated AND received-unallocated < gross',
            'advance' => 'advance > 0',
            'debt' => 'debt > 0',
            'overdue' => 'overdue > 0',
            'loss' => 'profit < 0',
            'overrun' => 'cost > period_plan',
            'missing' => "sale IS NULL AND status='confirmed'",
            'posted' => 'revenue > 0',
            'review' => 'unallocated>0 OR preliminary OR overdue > 0 OR planned IS NULL OR missing_vat_terms OR possible_duplicate OR date_difference',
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
                SELECT p.deal_id,bool_or(p.assigned_at>p.paid_at AND p.gross>p.reassigned) AS date_difference,sum(CASE WHEN p.assigned_at>:day THEN p.gross-p.reassigned ELSE p.unallocated END) AS unallocated,sum(p.gross-p.reassigned) AS received,sum(p.gross-p.reassigned) FILTER (WHERE paid_at>=:start) AS inflow,
                    sum(advance_vat) FILTER (WHERE coalesce(assigned_at,paid_at) BETWEEN :start AND :day) AS advance_vat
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
                    bool_or(EXISTS (SELECT 1 FROM deal_sales s WHERE s.company_id=:company AND s.deal_id=a.deal_id AND s.cancelled_at IS NULL
                        AND s.recognized_at<>a.incurred_on AND (s.breakdown IS NULL OR (s.breakdown->'sources'->(a.id::text)->>'amount')::numeric>0))) AS date_difference
                FROM deal_cost_allocations a JOIN target d ON d.id=a.deal_id
                WHERE a.company_id=:company AND a.detached_at IS NULL GROUP BY a.deal_id
            ), costs AS (
                SELECT c.deal_id,sum(input_vat) AS input_vat,sum(deductible_vat) AS deductible,
                    sum(input_vat) FILTER (WHERE deductible_vat IS NULL) AS pending_vat,
                    count(*)>count(DISTINCT (charge_type_id,recognized_at,amount)) AS possible_duplicate,
                    bool_or(EXISTS (SELECT 1 FROM deal_sales s WHERE s.company_id=:company AND s.deal_id=c.deal_id AND s.cancelled_at IS NULL
                        AND s.recognized_at<>c.recognized_at::date AND (s.breakdown->'charges'->(c.id::text)->>'amount')::numeric>0)) AS date_difference,
                    bool_or(input_vat IS NULL OR (input_vat>0 AND deductible_vat IS NULL)) AS preliminary
                FROM deal_charges c JOIN target d ON d.id=c.deal_id GROUP BY c.deal_id
            ), estimate AS (
                SELECT i.deal_id,CASE WHEN count(*)=count(planned_cost) THEN sum(planned_cost) END AS planned,
                    CASE WHEN count(*)=count(vat_amount) THEN sum(vat_amount) END AS planned_vat
                FROM deal_items i JOIN target d ON d.id=i.deal_id GROUP BY i.deal_id
            ), documents AS (
                SELECT s.*,s.recognized_at BETWEEN :start AND :day AS in_period,
                    CASE WHEN s.breakdown IS NULL THEN d.total_direct_cost+coalesce(a.allocated_cost,0.00)
                        ELSE (s.breakdown->>'cost')::numeric END AS sale_cost,
                    CASE WHEN s.breakdown IS NULL THEN e.planned ELSE (s.breakdown->>'planned')::numeric END AS sale_plan,
                    CASE WHEN s.breakdown IS NULL THEN c.input_vat ELSE (s.breakdown->>'input')::numeric END AS sale_input,
                    CASE WHEN s.breakdown IS NULL THEN c.deductible ELSE (s.breakdown->>'deductible')::numeric END AS sale_deduction
                FROM sales s JOIN target d ON d.id=s.deal_id
                LEFT JOIN allocated a ON a.deal_id=s.deal_id LEFT JOIN costs c ON c.deal_id=s.deal_id
                LEFT JOIN estimate e ON e.deal_id=s.deal_id WHERE s.cancelled_at IS NULL
            ), recognized AS (
                SELECT deal_id,
                    (array_agg(id ORDER BY recognized_at DESC,created_at DESC,id DESC) FILTER (WHERE recognized_at<=:day))[1] AS sale,
                    max(recognized_at) FILTER (WHERE recognized_at<=:day) AS recognized_at,
                    min(due_date) FILTER (WHERE recognized_at<=:day AND applied<gross) AS due_date,
                    CASE WHEN count(*)=1 THEN (array_agg(finance_id))[1] END AS finance_id,
                    CASE WHEN count(*)=1 THEN (array_agg(cost_document_id))[1] END AS cost_document_id,
                    sum(gross) FILTER (WHERE recognized_at<=:day) AS realized,
                    sum(gross-vat) FILTER (WHERE in_period) AS revenue,
                    sum(sale_cost) FILTER (WHERE in_period) AS cost,
                    sum(sale_cost) FILTER (WHERE recognized_at<=:day) AS cumulative_cost,
                    sum(sale_input) FILTER (WHERE in_period) AS input_vat,
                    sum(sale_deduction) FILTER (WHERE in_period) AS deductible,
                    sum(vat) FILTER (WHERE tax_date BETWEEN :start AND :day) AS vat,
                    CASE WHEN bool_and(sale_plan IS NOT NULL) FILTER (WHERE in_period)
                        THEN sum(sale_plan) FILTER (WHERE in_period) END AS period_plan
                FROM documents GROUP BY deal_id
            ), facts AS (
                SELECT d.*,s.sale,s.recognized_at,s.due_date,s.finance_id,s.cost_document_id,s.period_plan,
                    coalesce(s.realized,0.00) AS realized,d.gross-coalesce(s.realized,0.00) AS unrealized,
                    round(100*coalesce(s.realized,0)/nullif(d.gross,0),2) AS completion,
                    d.total_direct_cost+coalesce(a.allocated_cost,0.00)-coalesce(s.cumulative_cost,0.00) AS unrecognized_cost,
                    coalesce(a.allocated_cost,0.00) AS allocated_cost, coalesce(a.source_cost,0.00) AS source_cost, (coalesce(a.date_difference,false) OR coalesce(c.date_difference,false) OR coalesce(p.date_difference,false)) AS date_difference,
                    coalesce(p.received,0.00) AS received,coalesce(p.inflow,0.00) AS inflow,coalesce(p.advance_vat,0.00) AS advance_vat,
                    coalesce(p.unallocated,0.00) AS unallocated, coalesce(p.received,0.00)-coalesce(b.applied,0.00)-coalesce(p.unallocated,0.00) AS advance,
                    coalesce(b.debt,0.00) AS debt,coalesce(b.overdue,0.00) AS overdue,coalesce(b.offset_vat,0.00) AS offset_vat,
                    e.planned,e.planned_vat,coalesce(c.preliminary,a.deal_id IS NULL) AS preliminary,
                    coalesce(c.pending_vat,0.00) AS pending_vat,coalesce(c.possible_duplicate,false) AS possible_duplicate,
                    e.planned_vat IS NULL AS missing_vat_terms,
                    coalesce(s.revenue,0.00) AS revenue,coalesce(s.cost,0.00) AS cost,
                    coalesce(s.input_vat,0.00) AS input_vat,coalesce(s.deductible,0.00) AS deductible,coalesce(s.vat,0.00) AS vat
                FROM target d LEFT JOIN recognized s ON s.deal_id=d.id
                LEFT JOIN payments p ON p.deal_id=d.id LEFT JOIN balances b ON b.deal_id=d.id
                LEFT JOIN allocated a ON a.deal_id=d.id LEFT JOIN costs c ON c.deal_id=d.id LEFT JOIN estimate e ON e.deal_id=d.id
            ), result AS (
                SELECT *,revenue-cost AS profit,
                    cost-period_plan AS cost_variance,
                    period_plan-cost AS profit_variance,
                    greatest(0.00,gross-received+unallocated) AS remaining,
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
                s.cancelled_at,s.cancellation_reason,s.breakdown,
                CASE WHEN s.cancelled_at IS NULL AND s.recognized_at<=? THEN s.gross-coalesce(sum(o.gross) FILTER (WHERE o.reversed_at IS NULL AND o.effective_at<=?),0.00) END AS outstanding,
                CASE WHEN s.cancelled_at IS NOT NULL THEN greatest(s.recognized_at,max(o.effective_at)) END AS "debtCancelledOn"
            FROM deal_sales s LEFT JOIN deal_offsets o ON o.company_id=s.company_id AND o.sale_id=s.id
            WHERE s.company_id=? AND s.deal_id=? GROUP BY s.id ORDER BY s.created_at DESC,s.id
            SQL, [$data['asOf'], $data['asOf'], ...$args]);
        foreach ($sales as &$sale) {
            if (null !== $sale['breakdown']) {
                $sale['breakdown'] = json_decode($sale['breakdown'], true, 512, \JSON_THROW_ON_ERROR);
            }
        }
        unset($sale);
        $payments = $this->db->fetchAllAssociative('SELECT id,cash_id,paid_at,coalesce(assigned_at,paid_at) AS assigned_at,gross-reassigned AS gross,reassigned,advance_vat,unallocated,detached_at,detach_reason FROM deal_payments WHERE company_id=? AND deal_id=? ORDER BY paid_at,created_at,id', $args);

        $groups = [];
        foreach ($this->db->fetchAllAssociative(<<<'SQL'
            SELECT p.cash_id,p.id,p.distribution_hash,string_agg(o.id::text, ',' ORDER BY o.id) AS offset_ids,d.number,p.gross-p.reassigned AS amount,p.unallocated,
                coalesce(json_agg(json_build_object('number',s.number,'amount',o.gross::text) ORDER BY s.number) FILTER (WHERE o.id IS NOT NULL),'[]') AS offsets
            FROM deal_payments p JOIN deals d ON d.company_id=p.company_id AND d.id=p.deal_id
            LEFT JOIN deal_offsets o ON o.company_id=p.company_id AND o.payment_id=p.id AND o.reversed_at IS NULL
            LEFT JOIN deal_sales s ON s.company_id=o.company_id AND s.id=o.sale_id
            WHERE p.company_id=? AND p.detached_at IS NULL AND p.cash_id IN (SELECT cash_id FROM deal_payments WHERE company_id=? AND deal_id=? AND detached_at IS NULL)
            GROUP BY p.id,d.number ORDER BY p.created_at,p.id
            SQL, [$companyId, ...$args]) as $part) {
            $part['offsets'] = json_decode($part['offsets'], true, 512, \JSON_THROW_ON_ERROR);
            $groups[$part['cash_id']][] = $part;
        }
        $versions = array_map(\App\Deals\Service\DealPaymentAllocator::version(...), $groups);
        foreach ($payments as &$payment) {
            $cashId = $payment['cash_id'];
            $payment['distribution_version'] = null;
            $payment['shares'] = [];
            if (null !== $payment['detached_at'] || '0.00' === $payment['gross']) {
                continue;
            }
            $payment['distribution_version'] = $versions[$cashId] ?? null;
            // Единственная расшифровка на поступление, даже при множестве дополнений.
            $group = $groups[$cashId] ?? [];
            unset($groups[$cashId]);
            $payment['shares'] = array_map(static function (array $part): array {
                unset($part['offset_ids'], $part['distribution_hash'], $part['cash_id']);

                return $part;
            }, $group);
        }
        unset($payment);

        $allocations = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT a.id,a.operation_id,a.document_id,a.number,a.category,a.supplier,a.amount,a.incurred_on,a.detached_at,a.reason,
                CASE WHEN a.detached_at IS NULL AND count(s.id)=1 THEN min(s.recognized_at) END AS recognized_on
            FROM deal_cost_allocations a LEFT JOIN deal_sales s ON s.company_id=a.company_id AND s.deal_id=a.deal_id AND s.cancelled_at IS NULL
                AND (s.breakdown IS NULL OR (s.breakdown->'sources'->(a.id::text)->>'amount')::numeric>0)
            WHERE a.company_id=? AND a.deal_id=? GROUP BY a.id ORDER BY a.created_at,a.id
            SQL, $args);

        return ['allocations' => $allocations, 'schedule' => $this->planning->schedule($companyId, $dealId), 'summary' => $data['items'][0] ?? null, 'sales' => $sales, 'payments' => $payments, 'terms' => $this->db->fetchAssociative('SELECT * FROM deal_terms WHERE company_id=? AND deal_id=?', $args) ?: null];
    }
}
