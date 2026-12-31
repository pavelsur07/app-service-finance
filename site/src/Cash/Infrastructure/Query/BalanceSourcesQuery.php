<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Facade\CashFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/** @phpstan-import-type BalanceSource from CashFacade */
final readonly class BalanceSourcesQuery
{
    public function __construct(private Connection $connection, private \App\Cash\Application\Category\CashflowCoreTemplateReader $core)
    {
    }

    /** @return list<array{id:string,name:string,direction:?string,code:?string,hint:?string}> */
    public function categories(string $companyId): array
    {
        Assert::uuid($companyId);
        $names = [];
        foreach ($this->core->read() as $group) {
            $stack = $group;
            while ($node = array_pop($stack)) {
                if ([] !== $node->children) {
                    array_push($stack, ...$node->children);
                } else {
                    $names[$node->direction->value][mb_strtolower($node->name)] = $node->code;
                }
            }
        }
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT c.id,c.name,c.operation_type AS direction,c.group_code AS code
            FROM cashflow_categories c
            WHERE c.company_id=? AND c.status='active' AND NOT c.is_system AND c.flow_kind<>'TECHNICAL'
                AND (c.operation_type IS NULL OR c.operation_type IN ('INFLOW','OUTFLOW'))
                AND NOT EXISTS (SELECT 1 FROM cashflow_categories sub WHERE sub.company_id=c.company_id AND sub.parent_id=c.id)
            ORDER BY c.name,c.id
            SQL, [$companyId]);
        $result = [];
        foreach ($rows as $row) {
            $result[] = ['id' => $row['id'], 'name' => $row['name'], 'direction' => $row['direction'], 'code' => $row['code'],
                'hint' => $names[$row['direction']][mb_strtolower(trim($row['name']))] ?? null];
        }

        return $result;
    }

    /** @param list<string> $ids
     * @return array<string,\App\Cash\Application\DTO\BalanceSourceSummary> платёж или исходная сторона перевода
     */
    public function balanceSourceSummaries(string $companyId, array $ids): array
    {
        $rows = $this->connection->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT i.id, t.occurred_at::date AS date,CASE WHEN t.deleted_at IS NULL THEN t.id END AS transaction_id,t.amount::text,t.currency,t.description
            FROM jsonb_array_elements_text(?::jsonb) i(id)
            LEFT JOIN cash_transfer tr ON tr.company_id=? AND tr.id=i.id::uuid
            JOIN cash_transaction t ON t.company_id=? AND t.id=COALESCE(tr.source_transaction_id,i.id::uuid)
            SQL, [json_encode($ids, \JSON_THROW_ON_ERROR), $companyId, $companyId]);

        return array_map(static fn (array $row) => new \App\Cash\Application\DTO\BalanceSourceSummary($row['date'], $row['transaction_id'], $row['amount'], $row['currency'], $row['description']), $rows);
    }

    /**
     * @param list<string>|null $sourceIds null — все операции
     * @param array{date:string,transactionId:string}|null $after последняя прочитанная операция: порция без повторного прохода прежних
     *
     * @return list<BalanceSource>
     */
    public function fetch(string $companyId, string $from, string $to, ?array $sourceIds, ?int $limit, int $offset, ?array $after = null): array
    {
        Assert::uuid($companyId);
        $parameters = ['company' => $companyId, 'start' => $from, 'end' => $to];
        $filter = '';
        if (null !== $sourceIds) {
            Assert::allUuid($sourceIds);
            $filter = <<<'SQL'
                AND (t.id IN (:sources) OR t.id IN (
                    SELECT source_transaction_id FROM cash_transfer WHERE company_id = :company AND id IN (:sources)
                )) AND COALESCE(tr.id, t.id) IN (:sources)
                SQL;
            $parameters['sources'] = $sourceIds;
        }

        if (null !== $after) {
            $filter .= ' AND t.occurred_at >= :afterDate AND (t.occurred_at, t.id) > (:afterDate, :afterId)';
            $parameters += ['afterDate' => $after['date'], 'afterId' => $after['transactionId']];
        }

        $page = null === $limit ? '' : sprintf('LIMIT %d OFFSET %d', max(1, $limit), max(0, $offset));
        // Один снимок на обе стороны перевода и все строки разбивки.
        $rows = $this->connection->fetchAllAssociative(<<<SQL
            SELECT t.id, t.occurred_at, t.amount, t.currency, t.direction, a.id AS account_id,
                   cp.id AS counterparty_id, c.id AS category_id, parts.items,
                   dst.currency AS target_currency, dst.amount AS target_amount,
                   t.occurred_at < a.opening_balance_date AS before_opening,
                   dst.occurred_at < da.opening_balance_date AS target_before_opening,
                   tr.id AS transfer_id, dst.id AS target_transaction_id, da.id AS target_id,
                   CASE
                       WHEN a.currency <> t.currency THEN 'Валюта операции отличается от валюты счета.'
                       WHEN t.amount <= 0 OR t.direction NOT IN ('INFLOW','OUTFLOW') THEN 'Проверьте сумму и направление операции.'
                       WHEN cp.id IS DISTINCT FROM t.counterparty_id THEN 'Контрагент недоступен.'
                       WHEN parts.invalid OR (parts.items IS NULL AND c.id IS DISTINCT FROM t.cashflow_category_id) THEN 'Статья ДДС недоступна.'
                       WHEN tr.id IS NULL AND t.is_transfer THEN 'Не найдена пара перевода.'
                       WHEN tr.id IS NOT NULL AND (
                           NOT t.is_transfer OR NOT dst.is_transfer OR da.id IS NULL OR a.id = da.id
                           OR t.direction <> 'OUTFLOW' OR dst.direction <> 'INFLOW'
                           OR dst.occurred_at <> t.occurred_at OR dst.amount <> t.amount
                           OR dst.currency <> t.currency OR da.currency <> dst.currency
                       ) THEN 'Проверьте счета, даты, суммы и валюты перевода.'
                   END AS issue
            FROM cash_transaction t
            JOIN money_account a ON a.id = t.money_account_id AND a.company_id = t.company_id
            LEFT JOIN cash_transfer tr ON tr.company_id = t.company_id AND tr.source_transaction_id = t.id AND tr.deleted_at IS NULL
            LEFT JOIN cash_transaction dst ON dst.company_id = t.company_id AND dst.id = tr.target_transaction_id AND dst.deleted_at IS NULL
            LEFT JOIN money_account da ON da.id = dst.money_account_id AND da.company_id = t.company_id
            LEFT JOIN counterparty cp ON cp.id = t.counterparty_id AND cp.company_id = t.company_id
            LEFT JOIN cashflow_categories c ON c.id = t.cashflow_category_id AND c.company_id = t.company_id
            LEFT JOIN LATERAL (
                SELECT json_agg(json_build_object('categoryId', sc.id, 'amount', s.amount::text) ORDER BY sc.id) AS items,
                       bool_or(sc.id IS NULL) AS invalid
                FROM cash_transaction_split s
                LEFT JOIN cashflow_categories sc ON sc.id = s.cashflow_category_id AND sc.company_id = s.company_id
                WHERE s.company_id = t.company_id AND s.cash_transaction_id = t.id
            ) parts ON true
            WHERE t.company_id = :company AND t.deleted_at IS NULL AND t.occurred_at BETWEEN :start AND :end
              AND NOT EXISTS (
                  SELECT 1 FROM cash_transfer incoming
                  JOIN cash_transaction src ON src.company_id = incoming.company_id AND src.id = incoming.source_transaction_id AND src.deleted_at IS NULL
                  WHERE incoming.company_id = t.company_id AND incoming.target_transaction_id = t.id AND incoming.deleted_at IS NULL
              )
              {$filter}
            ORDER BY t.occurred_at, t.id {$page}
            SQL, $parameters, null === $sourceIds ? [] : ['sources' => ArrayParameterType::STRING]);

        $sources = [];
        foreach ($rows as $row) {
            /** @var list<array{categoryId:?string,amount:string}> $parts */
            $parts = match (true) {
                null !== $row['transfer_id'] => [],
                null !== $row['items'] => json_decode($row['items'], true, flags: \JSON_THROW_ON_ERROR),
                default => [['categoryId' => $row['category_id'], 'amount' => $row['amount']]],
            };
            $sources[] = [
                'id' => $row['transfer_id'] ?? $row['id'],
                'date' => $row['occurred_at'],
                'currency' => $row['currency'],
                'amount' => $row['amount'],
                'inflow' => CashDirection::INFLOW->value === $row['direction'],
                'accountId' => $row['account_id'],
                'targetId' => $row['target_id'],
                'counterpartyId' => $row['counterparty_id'],
                'parts' => $parts,
                'issue' => $row['issue'],
                'transactionId' => $row['id'],
                'targetTransactionId' => $row['target_transaction_id'],
                'targetCurrency' => $row['target_currency'],
                'targetAmount' => $row['target_amount'],
                'targetBeforeOpening' => (bool) $row['target_before_opening'],
                'beforeOpening' => (bool) $row['before_opening'],
            ];
        }

        return $sources;
    }
}
