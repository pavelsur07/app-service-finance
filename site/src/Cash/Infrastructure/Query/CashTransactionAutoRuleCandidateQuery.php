<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashRuleLearningOperation;
use App\Cash\Application\DTO\CashRulePhraseExample;
use App\Cash\Application\DTO\CashRulePhraseTarget;
use App\Cash\Application\DTO\CashRulePhraseWindow;
use App\Cash\Application\DTO\CashTransactionAutoRuleCandidate;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleOperationType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Webmozart\Assert\Assert;

final readonly class CashTransactionAutoRuleCandidateQuery
{
    public const PERIOD_DAYS = 180;
    public const MIN_SAMPLES = 5;
    public const MIN_DISTINCT_DATES = 3;
    public const MAX_CANDIDATES = 100;

    /** Joins for the current transaction alias tx, scoped by :companyId and :cashTransactionClass. */
    public const HUMAN_CATEGORY_JOINS = <<<'SQL'
        -- Кандидат в правило обязан иметь ровно одну категорию: правило проставляет
        -- одну, и транзакция, разнесённая по нескольким статьям, чистой выборкой
        -- быть не может. Допускается только единственная строка с текущей статьёй.
        LEFT JOIN LATERAL (
            SELECT (min(s.cashflow_category_id::text))::uuid AS cashflow_category_id, bool_and(s.source = 'manual') AS is_manual
            FROM cash_transaction_split s
            WHERE s.cash_transaction_id = tx.id AND s.company_id = :companyId
            HAVING count(*) = 1
        ) split ON true
        INNER JOIN LATERAL (
            SELECT BOOL_AND(
                latest_audit.actor_user_id IS NOT NULL
                AND (
                    COALESCE(
                        latest_audit.diff::jsonb #>> '{changes,cashflowCategory,after}',
                        latest_audit.diff::jsonb #>> '{changes,cashflowCategory,1}',
                        latest_audit.diff::jsonb #>> '{cashflowCategory,after}',
                        latest_audit.diff::jsonb #>> '{cashflowCategory,1}',
                        latest_audit.diff::jsonb #>> '{cashflowCategory}'
                    ) = split.cashflow_category_id::text
                    OR (latest_audit.action = 'CREATE' AND split.is_manual)
                    OR (latest_audit.diff::jsonb #>> '{splits,1,0,category}' = split.cashflow_category_id::text
                        AND latest_audit.diff::jsonb #>> '{splits,1,0,source}' = 'manual')
                ) IS TRUE
                AND latest_audit.diff::jsonb #> '{autoRules,cashflowCategory}' IS NULL
                AND latest_audit.diff::jsonb #> '{aiSuggestion,cashflowCategory}' IS NULL
            ) AS manually_confirmed
            FROM (
                SELECT audit.actor_user_id, audit.diff, audit.action
                FROM audit_log audit
                WHERE audit.company_id = :companyId
                  AND audit.entity_class = :cashTransactionClass
                  AND audit.entity_id = tx.id::text
                  AND (
                      jsonb_exists(audit.diff::jsonb, 'cashflowCategory')
                      OR audit.diff::jsonb #> '{changes,cashflowCategory}' IS NOT NULL
                      OR (
                          audit.action = 'CREATE'
                          OR (jsonb_exists(audit.diff::jsonb, 'splits') AND (
                              jsonb_path_query_array(audit.diff::jsonb, '$.splits[0][*].category')
                                <> jsonb_path_query_array(audit.diff::jsonb, '$.splits[1][*].category')
                              OR jsonb_path_query_array(audit.diff::jsonb, '$.splits[0][*].source')
                                <> jsonb_path_query_array(audit.diff::jsonb, '$.splits[1][*].source')
                          ))
                      )
                  )
                -- CREATE не содержит diff и служит подтверждением только до первой смены статьи.
                ORDER BY (audit.action = 'CREATE'), audit.created_at DESC
                FETCH FIRST 1 ROW WITH TIES
            ) latest_audit
        ) latest_category_audit ON TRUE
        SQL;

    public const HUMAN_CATEGORY_DECISION = <<<'SQL'
        split.cashflow_category_id = tx.cashflow_category_id AND (latest_category_audit.manually_confirmed OR
        SQL
        .' '.CashCategoryReviewQuery::CURRENT_VERDICT.')';

    private const CONFIRMED = <<<'SQL'
            WITH confirmed_transactions AS (
                SELECT
                    tx.id, tx.description, category.name AS category_name,
                    (category.status = 'active' AND NOT category.is_system AND NOT EXISTS (
                        SELECT 1 FROM cashflow_categories child WHERE child.company_id = :companyId AND child.parent_id = category.id
                    )) AS category_assignable,
                    tx.direction,
                    tx.occurred_at,
                    split.cashflow_category_id,
                    tx.counterparty_id,
                    tx.money_account_id,
                    tx.currency,
                    tx.import_source,
                    tx.doc_type,
                    tx.is_transfer, tx.amount, tx.card_payment,
                    counterparty.name AS counterparty_name,
                    counterparty.is_archived AS counterparty_is_archived,
                    money_account.name AS money_account_name
                FROM cash_transaction tx
            SQL
        .' '.self::HUMAN_CATEGORY_JOINS.' '.<<<'SQL'
                INNER JOIN money_account
                    ON money_account.id = tx.money_account_id
                    AND money_account.company_id = :companyId
                INNER JOIN cashflow_categories category
                    ON category.id = split.cashflow_category_id
                    AND category.company_id = :companyId
                    AND category.system_code IS DISTINCT FROM 'CF_UNALLOC'
                    AND category.system_code IS DISTINCT FROM 'UNALLOCATED'
                LEFT JOIN counterparty
                    ON counterparty.id = tx.counterparty_id
                    AND counterparty.company_id = :companyId
                WHERE tx.company_id = :companyId AND
            SQL
        .' '.self::HUMAN_CATEGORY_DECISION.' '.<<<'SQL'
                  AND NOT EXISTS (SELECT 1 FROM cash_transfer tr WHERE tr.company_id = :companyId
                      AND tx.id IN (tr.source_transaction_id, tr.target_transaction_id))
                  AND tx.deleted_at IS NULL
                  AND tx.occurred_at >= :from
                  AND tx.occurred_at <= :to
                  AND money_account.is_active = true
            )
            SQL;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<CashTransactionAutoRuleCandidate>
     */
    public function findForCompany(
        string $companyId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        int $limit = self::MAX_CANDIDATES,
        int $offset = 0,
    ): array {
        Assert::uuid($companyId);

        $sql = self::CONFIRMED.<<<'SQL'
            , samples AS (
                SELECT
                    confirmed.id, confirmed.direction,
                    confirmed.occurred_at,
                    confirmed.cashflow_category_id, confirmed.category_assignable,
                    signal.field,
                    signal.value,
                    signal.value_label
                FROM confirmed_transactions confirmed
                CROSS JOIN LATERAL (VALUES
                    (
                        'COUNTERPARTY',
                        CASE WHEN confirmed.counterparty_is_archived = false THEN confirmed.counterparty_id::text END,
                        CASE WHEN confirmed.counterparty_is_archived = false THEN confirmed.counterparty_name END
                    ),
                    ('MONEY_ACCOUNT', confirmed.money_account_id::text, confirmed.money_account_name),
                    (
                        'IMPORT_SOURCE',
                        CASE
                            WHEN confirmed.import_source IS NULL THEN '__MISSING__'
                            WHEN NULLIF(TRIM(confirmed.import_source), '') IS NULL THEN NULL
                            ELSE confirmed.import_source
                        END,
                        CASE
                            WHEN confirmed.import_source IS NULL THEN 'Источник не указан'
                            WHEN NULLIF(TRIM(confirmed.import_source), '') IS NULL THEN NULL
                            ELSE confirmed.import_source
                        END
                    ),
                    ('CURRENCY', confirmed.currency, confirmed.currency),
                    ('DOCUMENT_TYPE', LOWER(TRIM(confirmed.doc_type)), TRIM(confirmed.doc_type)),
                    (
                        'IS_TRANSFER',
                        CASE WHEN confirmed.is_transfer THEN 'true' ELSE 'false' END,
                        CASE WHEN confirmed.is_transfer THEN 'Да' ELSE 'Нет' END
                    )
                ) AS signal(field, value, value_label)
                WHERE signal.value IS NOT NULL AND signal.value <> ''
            ), ranked_samples AS (
                SELECT id, occurred_at, field, value, value_label, direction, cashflow_category_id, category_assignable,
                    row_number() OVER (PARTITION BY field, value, direction ORDER BY occurred_at DESC, id) AS example_rank
                FROM samples
            ), candidates AS (
                SELECT
                    samples.field,
                    samples.value,
                    MIN(samples.value_label) AS value_label,
                    samples.direction,
                    MIN(samples.cashflow_category_id::text) AS category_id,
                    json_agg(json_build_object('id', samples.id, 'date', samples.occurred_at) ORDER BY samples.example_rank)
                        FILTER (WHERE samples.example_rank <= 5) AS examples,
                    COUNT(*) AS sample_count,
                    COUNT(DISTINCT samples.occurred_at) AS distinct_date_count
                FROM ranked_samples samples
                GROUP BY samples.field, samples.value, samples.direction
                HAVING COUNT(*) >= :minSamples
                   AND COUNT(DISTINCT samples.occurred_at) >= :minDistinctDates
                   AND COUNT(DISTINCT samples.cashflow_category_id) = 1
                   AND BOOL_AND(samples.category_assignable)
            )
            SELECT
                candidates.field,
                candidates.value,
                candidates.value_label,
                candidates.direction,
                candidates.category_id,
                category.name AS category_name,
                candidates.examples, candidates.sample_count,
                candidates.distinct_date_count
            FROM candidates
            INNER JOIN cashflow_categories category
                ON category.id = candidates.category_id::uuid
                AND category.company_id = :companyId
                AND category.status = 'active'
            ORDER BY candidates.sample_count DESC, candidates.field, candidates.value, candidates.direction
            LIMIT :limit OFFSET :offset
            SQL;

        $rows = $this->connection->executeQuery(
            $sql,
            [
                'companyId' => $companyId,
                'cashTransactionClass' => CashTransaction::class,
                'from' => $from,
                'to' => $to,
                'minSamples' => self::MIN_SAMPLES,
                'minDistinctDates' => self::MIN_DISTINCT_DATES,
                'limit' => $limit, 'offset' => $offset,
            ],
            [
                'from' => Types::DATE_IMMUTABLE,
                'to' => Types::DATE_IMMUTABLE,
                'minSamples' => Types::INTEGER,
                'minDistinctDates' => Types::INTEGER,
                'limit' => Types::INTEGER, 'offset' => Types::INTEGER,
            ],
        )->fetchAllAssociative();

        return array_map(
            static fn (array $row): CashTransactionAutoRuleCandidate => new CashTransactionAutoRuleCandidate(
                field: CashTransactionAutoRuleConditionField::from((string) $row['field']),
                value: (string) $row['value'],
                valueLabel: (string) $row['value_label'],
                operationType: CashTransactionAutoRuleOperationType::from((string) $row['direction']),
                categoryId: (string) $row['category_id'],
                categoryName: (string) $row['category_name'],
                sampleCount: (int) $row['sample_count'],
                distinctDateCount: (int) $row['distinct_date_count'],
                examples: json_decode((string) $row['examples'], true, flags: \JSON_THROW_ON_ERROR),
            ),
            $rows,
        );
    }

    /** @return list<CashRuleLearningOperation> */
    public function learningHistory(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative(self::CONFIRMED.<<<'SQL'
            SELECT id, occurred_at, cashflow_category_id, category_name, category_assignable, direction,
                   CASE WHEN counterparty_is_archived = false THEN counterparty_id END AS party,
                   counterparty_name, money_account_id, money_account_name, description, amount, currency, doc_type,
                   CASE WHEN is_transfer = false AND (
                       (direction = 'INFLOW' AND card_payment::jsonb ->> 'kind' = 'REFUND')
                       OR (direction = 'OUTFLOW' AND card_payment::jsonb ->> 'kind' = 'PURCHASE')
                   ) THEN card_payment::jsonb ->> 'merchant' END AS merchant
            FROM confirmed_transactions
            ORDER BY occurred_at, id
            LIMIT :limit
            SQL, [
            'companyId' => $companyId, 'cashTransactionClass' => CashTransaction::class,
            'from' => $from, 'to' => $to, 'limit' => $limit,
        ], ['from' => Types::DATE_IMMUTABLE, 'to' => Types::DATE_IMMUTABLE, 'limit' => Types::INTEGER]);

        return array_map(static fn (array $row): CashRuleLearningOperation => new CashRuleLearningOperation($row), $rows);
    }

    /** @return list<CashRulePhraseTarget> */
    public function phraseTargets(string $companyId, CashRulePhraseWindow $window): array
    {
        $rows = $this->connection->fetchAllAssociative(self::CONFIRMED.<<<'SQL'
            SELECT counterparty_id, counterparty_name, direction, cashflow_category_id AS category_id, category_name
            FROM confirmed_transactions
            WHERE category_assignable AND counterparty_is_archived = false AND nullif(trim(description), '') IS NOT NULL
            GROUP BY counterparty_id, counterparty_name, direction, cashflow_category_id, category_name
            HAVING count(*) >= 2
            ORDER BY count(*) DESC, counterparty_name, category_name, direction, counterparty_id, cashflow_category_id
            LIMIT 100
            SQL, $this->periodParameters($companyId, self::PERIOD_DAYS, $window->trainingFrom, $window->trainingTo()));

        return array_map(CashRulePhraseTarget::fromRow(...), $rows);
    }

    /**
     * $sampleForCategory ограничивает выгрузку в ИИ 30 последними платежами в каждой группе.
     * Локальная проверка фразы охватывает всю подтверждённую историю за период.
     *
     * @param list<string>|null $correctedNegatives
     *
     * @return iterable<CashRulePhraseExample>
     */
    public function phraseHistory(
        string $companyId,
        string $counterpartyId,
        string $direction,
        int $lookbackDays = self::PERIOD_DAYS,
        ?string $sampleForCategory = null,
        ?string $from = null,
        ?string $to = null,
        bool $includeBlank = false,
        ?array $correctedNegatives = null,
    ): iterable {
        $sql = self::CONFIRMED.<<<'SQL'
            , phrase_history AS NOT MATERIALIZED (
                SELECT id, occurred_at, description, cashflow_category_id AS category_id, category_name, category_assignable
                FROM confirmed_transactions
                WHERE counterparty_id = :counterparty AND counterparty_is_archived = false
                  AND direction = :direction AND (CAST(:includeBlank AS boolean) OR nullif(trim(description), '') IS NOT NULL)
            )
            SQL;
        $parameters = $this->periodParameters($companyId, $lookbackDays, $from, $to) + ['counterparty' => $counterpartyId, 'direction' => $direction, 'includeBlank' => $includeBlank ? 'true' : 'false'];
        $select = ' SELECT id, occurred_at, description, category_id, category_name, category_assignable FROM phrase_history';
        $types = [];
        if (null === $sampleForCategory) {
            $sql .= $select;
        } else {
            $parameters['target'] = $sampleForCategory;
            $negativeWhere = 'category_id <> :target';
            if (null !== $correctedNegatives) {
                $negativeWhere .= ' AND id IN (:corrections)';
                $parameters['corrections'] = $correctedNegatives;
                $types['corrections'] = ArrayParameterType::STRING;
            }
            $sql .= ' ('.$select.' WHERE category_id = :target ORDER BY occurred_at DESC, id LIMIT 30)'
                .' UNION ALL ('.$select.' WHERE '.$negativeWhere.' ORDER BY occurred_at DESC, id LIMIT 30)';
        }
        $rows = $this->connection->iterateAssociative($sql.' ORDER BY occurred_at DESC, id', $parameters, $types);
        foreach ($rows as $row) {
            yield new CashRulePhraseExample((string) $row['id'], (string) $row['occurred_at'], (string) $row['description'], (string) $row['category_id'], (string) $row['category_name'], (bool) $row['category_assignable']);
        }
    }

    /** @return array<string, string> */
    private function periodParameters(string $companyId, int $lookbackDays, ?string $from, ?string $to): array
    {
        $today = new \DateTimeImmutable('today');

        return [
            'companyId' => $companyId, 'cashTransactionClass' => CashTransaction::class,
            'from' => $from ?? $today->modify('-'.min($lookbackDays, self::PERIOD_DAYS).' days')->format('Y-m-d'),
            'to' => $to ?? $today->format('Y-m-d'),
        ];
    }
}
