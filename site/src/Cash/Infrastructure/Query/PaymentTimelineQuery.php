<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\Service\PaymentPlan\ForecastBalanceService;
use App\Cash\Application\Service\PaymentPlan\TimelineRubValuation;
use App\Cash\Enum\FiatCurrency;
use App\Company\Entity\Company;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class PaymentTimelineQuery
{
    public function __construct(private Connection $db, private ForecastBalanceService $forecast, private FxRateStore $fx, private TimelineRubValuation $valuation, private CashReportQuery $reports)
    {
    }

    /**
     * @param list<string> $accounts
     *
     * @return array<string,mixed>
     */
    public function __invoke(Company $company, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, array $accounts = [], string $view = 'ALL'): array
    {
        // Одним снимком: иначе план, отменённый между чтениями, попал бы и в прогноз, и в «вне прогноза».
        [$snapshot, $outside] = $this->forecast->snapshot(fn (): array => [
            $this->snapshot((string) $company->getId(), $from, $to, $today, $accounts, $view),
            $this->outside((string) $company->getId(), $from, $to, $accounts, $view),
        ]);

        return $this->calculate($snapshot, $from, $to, $today) + ['outside' => $outside];
    }

    /**
     * @param list<string> $selected
     *
     * @return array<string,mixed>
     */
    public function snapshot(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, array $selected, string $view = 'ALL'): array
    {
        return $this->forecast->snapshot(function () use ($companyId, $from, $to, $today, $selected, $view): array {
            $params = ['company' => $companyId];
            $catalog = $this->db->fetchAllAssociative('SELECT id, name, currency FROM money_account WHERE company_id = :company ORDER BY name,id', $params);
            $accounts = array_column($catalog, 'name', 'id');
            $accountCurrencies = array_column($catalog, 'currency', 'id');
            $rates = $this->fx->ratesInForce(FiatCurrency::values(), min($from, $today)->modify('-1 day'), $today);
            if (array_diff($selected, array_keys($accounts))) {
                throw new NotFoundHttpException('Счёт недоступен.');
            }
            $params['start'] = min($from, $today)->format('Y-m-d');
            $params['today'] = $today->format('Y-m-d');
            $rows = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT a.id, a.opening_balance_date, d.day::date AS date, b.closing_balance AS closing,
                    CASE WHEN b.date = d.day THEN b.opening_balance ELSE b.closing_balance END AS opening,
                    CASE WHEN b.date = d.day THEN b.inflow END AS inflow,
                    CASE WHEN b.date = d.day THEN b.outflow END AS outflow
                FROM money_account a
                CROSS JOIN generate_series(CAST(:start AS timestamp),CAST(:today AS timestamp),interval '1 day') d(day)
                LEFT JOIN LATERAL (
                    SELECT date, opening_balance, closing_balance, inflow, outflow FROM money_account_daily_balance
                    WHERE company_id = :company AND money_account_id = a.id AND currency = a.currency
                      AND date BETWEEN a.opening_balance_date AND d.day::date
                    ORDER BY date DESC LIMIT 1
                ) b ON true
                WHERE a.company_id = :company
                SQL, $params);
            $params['finish'] = max($today->modify('+60 days'), $to)->format('Y-m-d');
            $plans = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT p.id, p.version, p.source, COALESCE(p.original_date,p.document_date) AS original, p.amount, p.type, p.status, p.expected_at AS date, p.is_frozen AS frozen,
                    a.id AS account, COALESCE(a.currency,p.currency,'RUB') AS currency, c.id AS category, c.name AS article,
                    cp.id AS counterparty, cp.name AS party, p.comment, p.recurrence_rule_id AS series,
                    t.id AS "transactionId", m.confirmed IS TRUE AS confirmed, t.occurred_at AS paid, m.id IS NOT NULL AS matched, m.id IS NOT NULL AND t.id IS NULL AS "deletedOperation"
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

            $items = [];
            foreach ($plans as $plan) {
                $plan['day'] = 'PAID' === $plan['status'] ? ($plan['paid'] ?? $plan['date']) : $plan['date'];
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

            $legs = $from < $today && 'ALL' === $view
                ? $this->reports->listRubValuedTransferLegs($companyId, $from, min($to, $today->modify('-1 day')))
                : [];

            return compact('legs', 'accounts', 'selected', 'rows', 'items', 'view', 'rates', 'accountCurrencies');
        });
    }

    /**
     * Планы периода, которых нет в прогнозе: отменённые и переводы.
     *
     * @param list<string> $accounts
     *
     * @return list<array<string,mixed>>
     */
    public function outside(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, array $accounts, string $view = 'ALL'): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT p.id, p.version, p.expected_at AS date, p.amount, p.type, p.status, COALESCE(a.currency,p.currency,'RUB') AS currency,
                a.id AS account, c.name AS article, cp.name AS party, p.comment
            FROM payment_plan p
            JOIN cashflow_categories c ON c.id=p.cashflow_category_id AND c.company_id=:company
            LEFT JOIN counterparty cp ON cp.id=p.counterparty_id AND cp.company_id=:company
            LEFT JOIN money_account a ON a.id=p.money_account_id AND a.company_id=:company
            WHERE p.company_id=:company AND p.expected_at BETWEEN :start AND :finish
              AND (p.type='TRANSFER' OR p.status='CANCELED') AND (:every OR a.id IN (:accounts))
              AND (:view = 'ALL' OR COALESCE(a.currency,p.currency,'RUB') = :view)
            ORDER BY p.expected_at,p.id
            SQL, [
            'company' => $companyId, 'start' => $from->format('Y-m-d'), 'finish' => $to->format('Y-m-d'),
            'every' => [] === $accounts, 'accounts' => $accounts, 'view' => $view,
        ], ['every' => ParameterType::BOOLEAN, 'accounts' => ArrayParameterType::STRING]);
    }

    /**
     * @param array<string,mixed> $snapshot
     *
     * @return array<string,mixed>
     */
    public function calculate(array $snapshot, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, bool $periodGaps = false, ?string $detailCurrency = null): array
    {
        $accountCurrencies = $snapshot['accountCurrencies'];
        $view = $snapshot['view'];
        $todayKey = $today->format('Y-m-d');
        $rates = $currencyGaps = $accountGaps = $accountSeries = $excluded = $parts = $plans = [];
        $groups = $posted = [];
        $ids = $snapshot['selected'] ?: array_keys($accountCurrencies);
        foreach ($ids as $id) {
            $groups[$accountCurrencies[$id]]['accounts'][$id] = $snapshot['accounts'][$id];
        }
        foreach ($snapshot['rows'] as $row) {
            $code = $accountCurrencies[$row['id']];
            if (isset($groups[$code]['accounts'][$row['id']])) {
                $groups[$code]['rows'][] = $row;
                // Для перенесённого начала учёта или пропуска в регистре нет оборота,
                // который можно было бы заменить суммой парной стороны перевода.
                if (null !== $row['inflow'] || null !== $row['outflow']) {
                    $posted[$row['id']][$row['date']] = true;
                }
            }
        }
        foreach ($snapshot['legs'] as $leg) {
            $code = $accountCurrencies[$leg->accountId] ?? null;
            if (isset($posted[$leg->accountId][$leg->date])) {
                $groups[$code]['legs'][$leg->date][$leg->direction][] = $leg;
            }
        }
        foreach ($snapshot['items'] as $item) {
            if ($snapshot['selected'] && !in_array($item['account'], $ids, true)) {
                continue;
            }
            $groups[$item['currency']]['items'][] = $item;
        }
        $currencies = array_values(array_unique([...FiatCurrency::values(), ...array_values($accountCurrencies)]));
        if ('ALL' !== $view && !in_array($view, $currencies, true)) {
            throw new \DomainException('Валюта недоступна.');
        }
        $groups['ALL' === $view ? 'RUB' : $view] ??= [];
        foreach ($currencies as $code) {
            $rates[$code] = ['rate' => $snapshot['rates']->rateOn($code, $today), 'date' => $snapshot['rates']->rateDateOn($code, $today)];
        }
        $base = ['accounts' => $snapshot['accounts'], 'today' => $todayKey, 'currency' => $view] + compact('rates', 'accountCurrencies', 'currencies');
        foreach ($groups as $code => $group) {
            if ('ALL' !== $view && $code !== $view) {
                continue;
            }
            $plans = array_merge($plans, $group['items'] ?? []);
            $part = $this->native($group + ['accounts' => [], 'rows' => [], 'items' => []], $from, $to, $today, $periodGaps);
            if (isset($part['unavailableReason'])) {
                $base['unavailableReason'] = $part['unavailableReason'];
                continue;
            }
            $accountGaps += $part['accountGaps'];
            $accountSeries += $part['accountSeries'];
            if ($periodGaps) {
                $base['currencyClosing'][$code] = $part['closing'];
            }
            if ($code === $detailCurrency) {
                $base['nativeSeries'] = $part['series'];
            }
            $currencyGaps[$code] = $part['gap'];
            $parts[$code] = $part + ['legs' => $group['legs'] ?? []];
        }
        $base += compact('plans', 'accountGaps', 'accountSeries', 'currencyGaps');
        if (isset($base['unavailableReason'])) {
            return $base;
        }
        if ('ALL' !== $view) {
            unset($parts[$view]['legs'], $parts[$view]['inputs']);

            return $base + ['excluded' => [], 'fxDifference' => '0.00'] + $parts[$view];
        }
        $result = $parts['RUB'];
        unset($parts['RUB'], $result['legs'], $result['inputs']);
        foreach ($parts as $code => $part) {
            $valued = $this->valuation->convert($part, $code, $snapshot['rates'], $from, $to, $today);
            if (null === $valued) {
                $excluded[] = $code;
                continue;
            }
            foreach (['current', 'opening', 'adjustment', 'inflow', 'outflow', 'closing'] as $field) {
                $result[$field] = bcadd($result[$field], $valued[$field], 2);
            }
            foreach ($valued['series'] as $date => $amount) {
                $result['series'][$date] = bcadd($result['series'][$date], $amount, 2);
            }
            foreach ($valued['flows'] as $date => $day) {
                foreach ($day as $type => $amount) {
                    $result['flows'][$date][$type] = bcadd($result['flows'][$date][$type] ?? '0', $amount, 2);
                }
            }
        }
        $result['gap'] = $this->gap($result['series'], $periodGaps ? $from->format('Y-m-d') : $todayKey, $periodGaps ? $to->format('Y-m-d') : $today->modify('+60 days')->format('Y-m-d'));
        $result['fxDifference'] = bcsub(
            bcadd($result['closing'], $result['outflow'], 2),
            bcadd(bcadd($result['opening'], $result['inflow'], 2), $result['adjustment'], 2), 2
        );

        return $base + compact('excluded') + $result;
    }

    /**
     * @param array<string,mixed> $snapshot
     *
     * @return array<string,mixed>
     */
    private function native(array $snapshot, \DateTimeImmutable $from, \DateTimeImmutable $to, \DateTimeImmutable $today, bool $periodGaps = false): array
    {
        $now = $today->format('Y-m-d');
        $first = $from->format('Y-m-d');
        $last = $to->format('Y-m-d');
        $start = min($from, $today);
        $horizon = $today->modify('+60 days');
        $ids = array_keys($snapshot['accounts']);
        $inputs = $flows = $facts = $totals = $series = $gaps = [];
        $opening = $inflow = $outflow = '0.00';
        foreach ($snapshot['rows'] as $row) {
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
                if ($date > $first && $date === $row['opening_balance_date']) {
                    $inputs[$date] = bcadd($inputs[$date] ?? '0', $row['opening'] ?? '0', 2);
                }
                if ($date === $first) {
                    $opening = bcadd($opening, $row['opening'] ?? '0', 2);
                }
                $inflow = bcadd($inflow, $row['inflow'] ?? '0', 2);
                $outflow = bcadd($outflow, $row['outflow'] ?? '0', 2);
            }
        }
        foreach ($snapshot['items'] as $plan) {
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
        foreach (['all', ...$ids] as $id) {
            $dto = $this->forecast->project($start, max($horizon, $to), $today, $totals[$id] ?? [], $facts[$id] ?? []);
            if (null !== $dto->unavailableReason) {
                return ['unavailableReason' => $dto->unavailableReason];
            }
            $series[$id] = $dto->series;
            $gaps[$id] = $this->gap($dto->series, $periodGaps ? $first : $now, $periodGaps ? $last : $horizon->format('Y-m-d'));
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

        return compact('inputs', 'flows', 'current', 'opening', 'inflow', 'outflow', 'closing', 'adjustment') + [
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
