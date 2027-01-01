<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use Doctrine\DBAL\Connection;

final readonly class PeriodChecks
{
    public function __construct(private Connection $db, private LedgerQuery $query, private CashReconciliation $reconciliation, private AccrualReconciliation $accruals)
    {
    }

    public function lastClosed(string $companyId): ?string
    {
        return $this->db->fetchOne('SELECT MAX(month) FROM balance_periods WHERE company_id=? AND is_closed=true', [$companyId]) ?: null;
    }

    public static function nextMonth(string $startDate, ?string $lastClosed): string
    {
        return null === $lastClosed ? LedgerQuery::date($startDate)->format('Y-m-01') : LedgerQuery::date($lastClosed)->modify('+1 month')->format('Y-m-01');
    }

    public function eligible(string $start, ?string $last): ?string
    {
        $month = self::nextMonth($start, $last);

        return $month < substr(CashPostingSettings::today(), 0, 7).'-01' ? $month : null;
    }

    public function drafts(string $companyId, string $month): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM balance_operations WHERE company_id=? AND status='draft' AND operation_date>=? AND operation_date<?", [$companyId, $month, LedgerQuery::date($month)->modify('+1 month')->format('Y-m-d')]);
    }

    /** @return array{month:string,through:string,checks:array<string,bool>,drafts:int,error:?string,cash:?array{total:int,missing:int},accruals:?array{total:int,missing:int,cost:string,manualProfit:int,manualAmount:string,manualPartial:int},manual:int} */
    public function inspect(string $companyId, string $month, ?string $eligible, bool $manage = false): array
    {
        if ($month !== $eligible) {
            throw new BalanceLedgerException('Закрывать можно последовательно только завершенные месяцы.');
        }
        $through = LedgerQuery::date($month)->format('Y-m-t');
        $invalid = $this->db->fetchAssociative(<<<'SQL'
WITH movements AS (
 SELECT l.account_id,o.id,o.operation_date,o.posting_sequence,o.kind,o.request_key,o.request_hash,SUM(CASE WHEN l.direction='increase' THEN l.amount::numeric ELSE -l.amount::numeric END) AS delta
 FROM balance_operations o JOIN balance_operation_lines l ON l.company_id=o.company_id AND l.operation_id=o.id
 WHERE o.company_id=:company AND o.status='posted' GROUP BY l.account_id,o.id
), running AS (
 SELECT account_id, COALESCE(request_key ~ '^(cash|accrual):.*:reverse$' AND LEAD(request_key) OVER w = left(request_key, -8) || ':post' AND LEAD(request_hash) OVER w = request_hash AND LEAD(posting_sequence) OVER w = posting_sequence + 1, FALSE) AS paired,
 SUM(delta) OVER(PARTITION BY account_id ORDER BY CASE WHEN kind='opening' THEN 0 ELSE 1 END,operation_date,posting_sequence ROWS UNBOUNDED PRECEDING) AS amount FROM movements
 WINDOW w AS (PARTITION BY account_id,operation_date ORDER BY posting_sequence)
), totals AS (SELECT account_id,SUM(delta) AS amount FROM movements GROUP BY account_id)
SELECT EXISTS(SELECT 1 FROM running r JOIN balance_accounts a ON a.id=r.account_id AND a.company_id=:company WHERE NOT a.allow_negative AND NOT r.paired AND r.amount<0)
 OR EXISTS(SELECT 1 FROM balance_accounts a LEFT JOIN totals t ON t.account_id=a.id LEFT JOIN balance_account_states s ON s.account_id=a.id AND s.company_id=a.company_id WHERE a.company_id=:company AND (s.id IS NULL OR s.balance<>COALESCE(t.amount,0)))
 AS states, EXISTS(SELECT 1 FROM balance_operations o JOIN balance_operation_lines l ON l.operation_id=o.id AND l.company_id=o.company_id JOIN balance_accounts a ON a.id=l.account_id AND a.company_id=l.company_id JOIN balance_articles c ON c.id=a.article_id AND c.company_id=a.company_id WHERE o.company_id=:company AND o.status='posted' GROUP BY o.id HAVING SUM((CASE WHEN c.type='asset' THEN 1 ELSE -1 END)*(CASE WHEN l.direction='increase' THEN l.amount::numeric ELSE -l.amount::numeric END))<>0) AS documents
SQL, ['company' => $companyId]);
        if (!$invalid) {
            throw new \LogicException('Нет результата проверки.');
        }
        $equal = '0' === $this->query->balance($companyId, CashPostingSettings::today())['difference'];
        $checks = ['completed' => true, 'equal' => !$invalid['documents'] && $equal, 'states' => !$invalid['states']];
        $error = match (true) {
            $invalid['states'] || $invalid['documents'] => 'Нарушена целостность учета: проверьте журнал, остатки и равенство сторон.',
            !$equal => 'Актив и пассив не равны.',
            default => null,
        };
        $cash = $accruals = null;
        $manual = 0;
        if (null !== $this->db->fetchOne("SELECT cash_settings->>'owner' FROM balance_books WHERE company_id=?", [$companyId])) {
            $report = $this->reconciliation->report($companyId, $through);
            $checks['cash'] = $report['matched'];
            if (!$report['matched']) {
                $error ??= 'Сначала сверьте остатки и проводки ДДС на конец месяца.';
            }
            if ($manage) {
                $cash = ['total' => $report['total'], 'missing' => $report['missing']];
            }
            $profit = $this->accruals->report($companyId, $through);
            if (null !== $profit) {
                $checks['accruals'] = $profit['matched'];
                $manual = $profit['manual'];
                if (!$profit['matched']) {
                    $error ??= 'Сначала проведите начисления ОПиУ за месяц.';
                }
                if ($manage) {
                    $accruals = array_intersect_key($profit, array_flip(['total', 'missing', 'cost', 'manualProfit', 'manualPartial'])) + ['manualAmount' => LedgerAmount::signedMinor($profit['manualSum'], 'RUB')];
                }
            }
        }
        $drafts = $this->drafts($companyId, $month);

        return compact('month', 'through', 'checks', 'drafts', 'error', 'cash', 'accruals', 'manual');
    }
}
