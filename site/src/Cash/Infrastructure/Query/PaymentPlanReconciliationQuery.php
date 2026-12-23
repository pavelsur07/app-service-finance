<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\PaymentPlan\ReconciliationRow;
use App\Cash\Enum\FiatCurrency;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class PaymentPlanReconciliationQuery
{
    public function __construct(private Connection $db)
    {
    }

    /**
     * @phpstan-impure
     *
     * @return list<ReconciliationRow>
     */
    public function preview(string $companyId, string $from, string $to, bool $exactOnly = false): array
    {
        // Факт в ±7 дней может иметь ещё один план за границей периода. Сужаем даты после подсчёта.
        $rows = $this->pairs($companyId, $from, $to, $exactOnly ? 'exact' : 'preview')->fetchAllAssociative();
        if (!$exactOnly && count($rows) > 1000) {
            throw new \DomainException('Больше 1000 вариантов сверки. Сократите период.');
        }

        return array_map(static fn (array $row): ReconciliationRow => new ReconciliationRow(...$row), $rows);
    }

    /** @return array<string,int> */
    public function counts(string $companyId, string $from, string $to): array
    {
        return array_map('intval', $this->pairs($companyId, $from, $to, 'counts')->fetchAllKeyValue());
    }

    /** @param 'counts'|'exact'|'preview' $mode */
    private function pairs(string $companyId, string $from, string $to, string $mode): \Doctrine\DBAL\Result
    {
        $sql = <<<'SQL'
            WITH plans AS (
                SELECT p.id, p.comment, p.expected_at, p.amount, p.type, p.version, p.money_account_id, p.counterparty_id,
                       p.cashflow_category_id, p.rejected_transactions, COALESCE(a.currency,p.currency,'RUB') AS currency,
                       c.name AS article, cp.name AS party, a.name AS account
                FROM payment_plan p
                JOIN cashflow_categories c ON c.company_id=:company AND c.id=p.cashflow_category_id
                LEFT JOIN money_account a ON a.company_id=:company AND a.id=p.money_account_id
                LEFT JOIN counterparty cp ON cp.company_id=:company AND cp.id=p.counterparty_id
                WHERE p.company_id=:company AND p.type <> 'TRANSFER' AND p.status IN ('PLANNED','APPROVED') AND p.amount>0
                  AND p.expected_at BETWEEN CAST(:start AS date)-14 AND CAST(:finish AS date)+14
                  AND NOT EXISTS (SELECT 1 FROM payment_plan_match m WHERE m.plan_id=p.id AND m.company_id=:company)
            ), facts AS (
                SELECT t.id, t.occurred_at::date AS paid, t.amount, t.currency, t.direction, t.money_account_id,
                       t.counterparty_id, s.cashflow_category_id, c.name AS article, cp.name AS party, a.name AS account,
                       t.xmin::text || '/' || s.xmin::text AS revision
                FROM cash_transaction t
                JOIN money_account a ON a.company_id=:company AND a.id=t.money_account_id
                JOIN cash_transaction_split s ON s.company_id=:company AND s.cash_transaction_id=t.id AND s.amount=t.amount
                JOIN cashflow_categories c ON c.company_id=:company AND c.id=s.cashflow_category_id
                LEFT JOIN counterparty cp ON cp.company_id=:company AND cp.id=t.counterparty_id
                WHERE t.company_id=:company AND t.deleted_at IS NULL AND NOT t.is_transfer AND t.amount>0
                  AND t.currency IN (:currencies)
                  AND t.occurred_at >= CAST(:start AS date)-7 AND t.occurred_at < CAST(:finish AS date)+8
                  AND NOT EXISTS (SELECT 1 FROM payment_plan_match m WHERE m.transaction_id=t.id AND m.company_id=:company)
                  AND NOT EXISTS (SELECT 1 FROM cash_transaction_split x WHERE x.company_id=:company AND x.cash_transaction_id=t.id AND x.id<>s.id)
            ), pairs AS (
                SELECT p.id AS plan, p.expected_at AS date, p.amount, p.currency, p.type AS direction, p.article, p.party, p.account, p.comment,
                    f.id AS transaction, f.paid, f.amount AS actual, f.article AS "actualArticle", f.party AS "actualParty", f.account AS "actualAccount",
                    CASE WHEN f.id IS NULL THEN 'missing'
                         WHEN count(*) OVER (PARTITION BY p.id)>1 OR count(*) OVER (PARTITION BY f.id)>1 THEN 'ambiguous'
                         WHEN p.amount=f.amount AND abs(p.expected_at-f.paid)<=1 AND p.money_account_id=f.money_account_id
                           AND p.counterparty_id=f.counterparty_id AND p.cashflow_category_id=f.cashflow_category_id THEN 'exact'
                         ELSE 'probable' END AS kind,
                    concat(p.version,'/',f.revision) AS revision
                FROM plans p LEFT JOIN facts f ON f.currency=p.currency AND f.direction=p.type
                  AND f.paid BETWEEN p.expected_at-7 AND p.expected_at+7
                  AND abs(f.amount-p.amount)*20<=p.amount
                  AND (p.money_account_id IS NULL OR p.money_account_id=f.money_account_id)
                  AND (p.counterparty_id IS NULL OR f.counterparty_id IS NULL OR p.counterparty_id=f.counterparty_id)
                  AND NOT COALESCE(p.rejected_transactions::jsonb @> jsonb_build_array(f.id::text),false)
            )
            SQL;

        $select = 'SELECT plan,date,amount,currency,direction,article,party,account,comment,transaction,paid,actual,"actualArticle","actualParty","actualAccount",kind,revision';
        $range = ' FROM pairs WHERE date BETWEEN :start AND :finish';
        $report = match ($mode) {
            'counts' => 'SELECT kind, COUNT(*)'.$range.' GROUP BY kind',
            'exact' => $select.$range." AND kind='exact' ORDER BY plan",
            'preview' => $select.$range.' ORDER BY date,plan,paid,transaction LIMIT 1001',
        };

        return $this->db->executeQuery($sql.' '.$report, ['company' => $companyId, 'start' => $from, 'finish' => $to, 'currencies' => FiatCurrency::values()], ['currencies' => ArrayParameterType::STRING]);
    }
}
