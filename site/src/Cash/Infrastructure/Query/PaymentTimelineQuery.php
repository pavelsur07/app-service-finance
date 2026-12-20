<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\Service\PaymentPlan\ForecastBalanceService;
use App\Company\Entity\Company;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PaymentTimelineQuery
{
    public function __construct(private Connection $db, private ForecastBalanceService $forecast)
    {
    }

    /**
     * @param list<string> $accounts
     *
     * @return array<string,mixed>
     */
    public function __invoke(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, array $accounts = []): array
    {
        $snapshot = $this->snapshot((string) $company->getId(), $from, $to, $today, $accounts);

        return $this->calculate($snapshot, $from, $to, $today);
    }

    /**
     * @param list<string> $selected
     *
     * @return array<string,mixed>
     */
    public function snapshot(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, array $selected): array
    {
        return $this->forecast->snapshot(function () use ($companyId, $from, $to, $today, $selected): array {
            $params = ['company' => $companyId];
            $accounts = $this->db->fetchAllKeyValue("SELECT id, name FROM money_account WHERE company_id = :company AND currency = 'RUB' ORDER BY name,id", $params);
            if (array_diff($selected, array_keys($accounts))) {
                throw new NotFoundHttpException('Счёт недоступен.');
            }
            $params['start'] = min($from, $today)->format('Y-m-d');
            $params['today'] = $today->format('Y-m-d');
            $rows = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT a.id, d.day::date AS date, b.closing_balance AS closing,
                    CASE WHEN b.date = d.day THEN b.opening_balance ELSE b.closing_balance END AS opening,
                    CASE WHEN b.date = d.day THEN b.inflow END AS inflow,
                    CASE WHEN b.date = d.day THEN b.outflow END AS outflow
                FROM money_account a
                CROSS JOIN generate_series(CAST(:start AS timestamp),CAST(:today AS timestamp),interval '1 day') d(day)
                LEFT JOIN LATERAL (
                    SELECT date, opening_balance, closing_balance, inflow, outflow FROM money_account_daily_balance
                    WHERE company_id = :company AND money_account_id = a.id AND currency = 'RUB'
                      AND date BETWEEN a.opening_balance_date AND d.day::date
                    ORDER BY date DESC LIMIT 1
                ) b ON true
                WHERE a.company_id = :company AND a.currency = 'RUB'
                SQL, $params);
            $params['finish'] = max($today->modify('+60 days'), $to)->format('Y-m-d');
            $plans = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT p.id, p.version, COALESCE(p.original_date,p.document_date) AS original, p.amount, p.type, p.status, p.expected_at AS date, p.is_frozen AS frozen,
                    a.id AS account, COALESCE(a.currency,p.currency,'RUB') AS currency, c.id AS category, c.name AS article,
                    cp.id AS counterparty, cp.name AS party, p.comment, p.recurrence_rule_id AS series,
                    t.occurred_at AS paid, m.id IS NOT NULL AS matched, m.id IS NOT NULL AND t.id IS NULL AS "deletedOperation"
                FROM payment_plan p
                JOIN cashflow_categories c ON c.id=p.cashflow_category_id AND c.company_id=:company
                LEFT JOIN counterparty cp ON cp.id=p.counterparty_id AND cp.company_id=:company
                LEFT JOIN money_account a ON a.id=p.money_account_id AND a.company_id=:company
                LEFT JOIN payment_plan_match m ON m.plan_id=p.id AND m.company_id=:company
                LEFT JOIN cash_transaction t ON t.id=m.transaction_id AND t.company_id=:company AND t.deleted_at IS NULL
                WHERE p.company_id=:company AND (p.money_account_id IS NULL OR a.id IS NOT NULL)
                  AND p.type <> 'TRANSFER' AND p.status <> 'CANCELED'
                  AND ((p.status='PAID' AND COALESCE(t.occurred_at,p.expected_at) BETWEEN :start AND :finish)
                    OR (p.status <> 'PAID' AND p.expected_at <= :finish))
                ORDER BY p.expected_at,p.id
                SQL, array_diff_key($params, ['today' => true]));
            $foreign = false;
            $items = [];
            foreach ($plans as $plan) {
                $plan['day'] = 'PAID' === $plan['status'] ? ($plan['paid'] ?? $plan['date']) : $plan['date'];
                if (null !== $plan['currency'] && 'RUB' !== $plan['currency']) {
                    $foreign = $foreign || ($plan['day'] >= $from->format('Y-m-d') && $plan['day'] <= $to->format('Y-m-d'));
                    continue;
                }
                $items[$plan['id']] = $plan;
            }

            $moves = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT h.plan_id, h.old_date, h.new_date FROM payment_plan_change h
                JOIN payment_plan p ON p.id=h.plan_id AND p.company_id=h.company_id
                WHERE h.company_id=? AND NOT h.undone AND h.old_date <> h.new_date AND p.status <> 'CANCELED'
                ORDER BY h.created_at, h.batch_id
                SQL, [$companyId]);
            foreach ($moves as $move) {
                if (isset($items[$move['plan_id']])) {
                    $items[$move['plan_id']]['moves'][] = ['from' => $move['old_date'], 'to' => $move['new_date']];
                }
            }

            return compact('accounts', 'selected', 'rows', 'items', 'foreign');
        });
    }

    /**
     * @param array<string,mixed> $snapshot
     *
     * @return array<string,mixed>
     */
    public function calculate(array $snapshot, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today): array
    {
        $now = $today->format('Y-m-d');
        $first = $from->format('Y-m-d');
        $last = $to->format('Y-m-d');
        $start = min($from, $today);
        $horizon = $today->modify('+60 days');
        $ids = $snapshot['selected'] ?: array_keys($snapshot['accounts']);
        $flows = $facts = $totals = $plans = $series = $gaps = [];
        $opening = $inflow = $outflow = '0.00';
        foreach ($snapshot['rows'] as $row) {
            if (!in_array($row['id'], $ids, true)) {
                continue;
            }
            $date = $row['date'];
            $facts[$row['id']][$date] = $row['closing'] ?? '0.00';
            $facts['all'][$date] = bcadd($facts['all'][$date] ?? '0', $row['closing'] ?? '0', 2);
            if ($date < $now && $date <= $last) {
                foreach (['inflow', 'outflow'] as $field) {
                    $key = strtoupper($field);
                    $flows[$date][$key] = bcadd($flows[$date][$key] ?? '0', $row[$field] ?? '0', 2);
                }
            }
            if ($last < $now && $date <= $last) {
                if ($date === $first) {
                    $opening = bcadd($opening, $row['opening'] ?? '0', 2);
                }
                $inflow = bcadd($inflow, $row['inflow'] ?? '0', 2);
                $outflow = bcadd($outflow, $row['outflow'] ?? '0', 2);
            }
        }
        foreach ($snapshot['items'] as $plan) {
            if ($snapshot['selected'] && !in_array($plan['account'], $ids, true)) {
                continue;
            }
            $plans[] = $plan;
            if ('PAID' === $plan['status']) {
                continue;
            }
            $date = $plan['date'];
            $key = 'INFLOW' === $plan['type'] ? 'inflow' : 'outflow';
            foreach (['all', $plan['account'] ?? 'none'] as $id) {
                $day = $totals[$id][$date] ?? ['inflow' => '0.00', 'outflow' => '0.00', 'minimum' => '0'];
                $day[$key] = bcadd($day[$key], $plan['amount'], 2);
                if (($date >= $now || 'outflow' === $key) && bccomp($plan['amount'], '0', 2) < 0) {
                    $day['minimum'] = $plan['amount'];
                }
                $totals[$id][$date] = $day;
            }
        }
        $current = $facts['all'][$now] ?? '0.00';
        $base = ['accounts' => $snapshot['accounts'], 'plans' => $plans, 'foreign' => $snapshot['foreign'], 'today' => $now];
        foreach (['all', ...$ids] as $id) {
            $dto = $this->forecast->project($start, max($horizon, $to), $today, $totals[$id] ?? [], null, $facts[$id] ?? []);
            if (null !== $dto->unavailableReason) {
                return $base + ['unavailableReason' => $dto->unavailableReason];
            }
            $series[$id] = $dto->series;
            $gaps[$id] = $this->gap($dto->series, $now, $horizon->format('Y-m-d'));
            if ('all' === $id && $first <= $now && $last >= $now) {
                $outflow = $dto->overdueOutflow;
                $flows[$now]['OUTFLOW'] = $outflow;
            }
        }
        $total = $series['all'];
        unset($series['all']);
        if ($last >= $now) {
            $opening = $first <= $now ? $current : $total[$from->modify('-1 day')->format('Y-m-d')];
            foreach ($totals['all'] ?? [] as $date => $day) {
                if ($date >= max($first, $now) && $date <= $last) {
                    $flows[$date]['INFLOW'] = $day['inflow'];
                    $flows[$date]['OUTFLOW'] = bcadd($flows[$date]['OUTFLOW'] ?? '0', $day['outflow'], 2);
                    $inflow = bcadd($inflow, $day['inflow'], 2);
                    $outflow = bcadd($outflow, $day['outflow'], 2);
                }
            }
        }
        $closing = $total[$last];
        $adjustment = bcsub(bcadd($closing, $outflow, 2), bcadd($opening, $inflow, 2), 2);

        return $base + compact('flows', 'current', 'opening', 'inflow', 'outflow', 'closing', 'adjustment') + [
            'series' => $total, 'accountSeries' => $series, 'gap' => $gaps['all'], 'accountGaps' => array_intersect_key($gaps, $series),
        ];
    }

    /**
     * @param array<string,string> $series
     *
     * @return array{start:string,end:?string,worst:array{date:string,amount:string}}|null
     */
    private function gap(array $series, string $today, string $until): ?array
    {
        $gap = null;
        foreach ($series as $date => $amount) {
            if ($date < $today || $date > $until) {
                continue;
            }
            if (bccomp($amount, '0', 2) < 0) {
                $gap ??= ['start' => $date, 'end' => null, 'worst' => compact('date', 'amount')];
                if (bccomp($amount, $gap['worst']['amount'], 2) < 0) {
                    $gap['worst'] = compact('date', 'amount');
                }
            } elseif (null !== $gap) {
                $gap['end'] = $date;
                break;
            }
        }

        return $gap;
    }
}
