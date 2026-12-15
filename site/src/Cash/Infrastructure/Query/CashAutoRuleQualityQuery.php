<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashAutoRuleCoverage;
use App\Cash\Application\DTO\CashAutoRuleQualityCounts;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
use App\Cash\Enum\Transaction\CashDirection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Pagerfanta\Adapter\CallbackAdapter;
use Pagerfanta\Pagerfanta;

final readonly class CashAutoRuleQualityQuery
{
    /**
     * Когорта — назначения по времени применения. Исправление относится к назначению, даже если
     * сделано позже конца периода. Лишь ближайшее изменение статьи может исправить это назначение.
     * У старых назначений с одинаковым временем порядок смен статей восстановить нельзя.
     * Такое соседство прерывает атрибуцию. Новые события записываются с микросекундами.
     */
    private const ASSIGNMENTS = <<<'SQL'
        WITH assignments AS (
            SELECT a.id, a.entity_id::uuid AS transaction_id, a.created_at,
                   a.diff #>> '{autoRules,cashflowCategory,id}' AS rule_id,
                   (a.diff #>> '{autoRules,cashflowCategory,revision}')::int AS revision,
                   a.diff #>> '{changes,cashflowCategory,after}' AS category_id
            FROM audit_log a
            WHERE a.company_id = :company AND a.entity_class = :class
              AND a.created_at >= :start AND a.created_at < :end
              AND a.diff #>> '{autoRules,cashflowCategory,id}' IN (:rules)
              AND a.diff #>> '{autoRules,cashflowCategory,revision}' IS NOT NULL
              AND a.diff #>> '{changes,cashflowCategory,after}' IS NOT NULL
              AND NOT EXISTS (
                  SELECT 1 FROM cashflow_categories placeholder
                  WHERE placeholder.company_id = a.company_id
                    AND placeholder.system_code IN (:unallocated, :legacyUnallocated)
                    AND placeholder.id::text = a.diff #>> '{changes,cashflowCategory,after}'
              )
        ), applications AS (
            SELECT a.rule_id, a.revision, a.transaction_id,
                   bool_or(correction.manual AND NOT correction.ambiguous) IS TRUE AS corrected,
                   bool_or(correction.ambiguous OR coalesce(verdict.ambiguous, false)) AS ambiguous,
                   bool_or(verdict.confirmed) IS TRUE AS confirmed
            FROM assignments a
            LEFT JOIN LATERAL (
                SELECT bool_and(first_change.manual) AS manual, min(first_change.created_at) AS changed_at,
                       count(DISTINCT first_change.manual) > 1
                           OR coalesce(min(first_change.created_at) = a.created_at, false) AS ambiguous
                FROM (
                    SELECT h.created_at, h.actor_user_id IS NOT NULL
                               AND h.diff #> '{autoRules,cashflowCategory}' IS NULL
                               AND h.diff #> '{aiSuggestion,cashflowCategory}' IS NULL AS manual
                    FROM audit_log h
                    WHERE h.entity_class = :class AND h.entity_id = a.transaction_id::text AND h.company_id = :company
                      AND h.id <> a.id AND h.created_at >= a.created_at
                      AND (h.diff #> '{changes,cashflowCategory}' IS NOT NULL OR h.diff -> 'cashflowCategory' IS NOT NULL
                           OR (jsonb_path_query_array(h.diff::jsonb, '$.splits[0][*].category')
                                <> jsonb_path_query_array(h.diff::jsonb, '$.splits[1][*].category')
                              AND NOT (h.diff::jsonb #> '{splits,0}' = '[]'::jsonb
                                AND jsonb_path_query_array(h.diff::jsonb, '$.splits[1][*].category') = jsonb_build_array(a.category_id))))
                    ORDER BY h.created_at FETCH FIRST 1 ROW WITH TIES
                ) first_change
            ) correction ON TRUE
            LEFT JOIN LATERAL (
                SELECT bool_or(review.decided_at = a.created_at OR review.decided_at = correction.changed_at) AS ambiguous,
                       bool_or(review.decided_at > a.created_at
                               AND (correction.changed_at IS NULL OR review.decided_at < correction.changed_at)) AS confirmed
                FROM cash_category_review_item review
                WHERE review.company_id = :company AND review.transaction_id = a.transaction_id
                  AND review.source = 'rule' AND review.verdict = 'confirmed'
                  AND review.category_after_id::text = a.category_id
                  AND review.decided_at >= a.created_at
                  AND (correction.changed_at IS NULL OR review.decided_at <= correction.changed_at)
            ) verdict ON TRUE
            GROUP BY a.rule_id, a.revision, a.transaction_id
        )
        SQL;

    private const FACTS = self::ASSIGNMENTS.<<<'SQL'
        , observations AS (
            SELECT rule_id, revision, transaction_id, TRUE AS assigned, corrected, FALSE AS conflicts,
                   confirmed AND NOT corrected AND NOT ambiguous AS confirmed,
                   ambiguous AND NOT corrected AS unknown, TRUE AS matched
            FROM applications
            UNION ALL
            SELECT rule_id::text, revision, transaction_id, FALSE, FALSE, TRUE, FALSE, FALSE, TRUE
            FROM cash_auto_rule_category_conflict
            WHERE company_id = :company AND rule_id IN (:rules) AND observed_at >= :start AND observed_at < :end
            UNION ALL
            SELECT split_part(r.key, ':', 1), CAST(split_part(r.key, ':', 2) AS int),
                   e.transaction_id, FALSE, FALSE, FALSE, FALSE, FALSE, TRUE
            FROM cash_auto_rule_evaluation e
            CROSS JOIN LATERAL jsonb_object_keys(e.matched_rules) r(key)
            WHERE e.company_id = :company AND e.observed_on >= :start AND e.observed_on < :end
              AND split_part(r.key, ':', 1) IN (:rules)
        ), facts AS (
            SELECT rule_id, revision, transaction_id, bool_or(assigned) AS assigned,
                   bool_or(corrected) AS corrected, bool_or(conflicts) AS conflicts,
                   bool_or(confirmed) AS confirmed, bool_or(unknown) AS unknown, bool_or(matched) AS matched
            FROM observations
            JOIN cash_transaction tx ON tx.id = transaction_id AND tx.company_id = :company
            GROUP BY rule_id, revision, transaction_id
        )
        SQL;

    /** Coverage uses the payment date. Match metrics deduplicate all observed outcomes in the period. */
    private const OPERATION_FACTS = <<<'SQL'
        WITH eligible_operations AS (
            SELECT tx.id, tx.occurred_at, tx.description, tx.amount, tx.currency, tx.direction,
                   tx.cashflow_category_id, coalesce(split.source IN ('manual', 'import'), false) AS known_nonautomatic,
                   TRUE AS eligible
            FROM cash_transaction tx
            JOIN companies company ON company.id = tx.company_id
            LEFT JOIN LATERAL (
                SELECT count(*) AS count, min(s.source) AS source
                FROM cash_transaction_split s
                WHERE s.company_id = :company AND s.cash_transaction_id = tx.id
            ) split ON TRUE
            WHERE tx.company_id = :company AND tx.deleted_at IS NULL
              AND tx.occurred_at >= :start AND tx.occurred_at < :end
              AND (company.finance_lock_before IS NULL OR tx.occurred_at >= company.finance_lock_before)
              AND split.count <= 1
              AND NOT EXISTS (
                  SELECT 1 FROM cash_transfer tr
                  WHERE tr.company_id = :company AND tx.id IN (tr.source_transaction_id, tr.target_transaction_id)
              )
        ), operation_facts AS (
            SELECT tx.id, tx.occurred_at, tx.description, tx.amount, tx.currency, tx.direction, tx.eligible,
                   coalesce(assignment.covered, false) AS covered,
                   tx.cashflow_category_id IS NOT NULL AND category.id IS NOT NULL
                       AND NOT tx.known_nonautomatic
                       AND (assignment.ambiguous OR NOT assignment.present) AS unattributed,
                   FALSE AS observed, FALSE AS no_match, FALSE AS category_conflict
            FROM eligible_operations tx
            LEFT JOIN cashflow_categories category ON category.id = tx.cashflow_category_id
                AND category.company_id = :company
                AND (category.system_code IS NULL OR category.system_code NOT IN (:unallocated, :legacyUnallocated))
            LEFT JOIN LATERAL (
                SELECT count(*) > 0 AS present, count(*) > 1 AS ambiguous,
                       count(*) = 1 AND bool_and(latest.rule_assignment) AS covered
                FROM (
                    SELECT h.diff #> '{autoRules,cashflowCategory,id}' IS NOT NULL
                           AND h.diff #>> '{changes,cashflowCategory,after}' = category.id::text AS rule_assignment
                    FROM audit_log h
                    WHERE category.id IS NOT NULL AND NOT tx.known_nonautomatic
                      AND h.entity_class = :class AND h.entity_id = tx.id::text AND h.company_id = :company
                      AND (h.diff #> '{changes,cashflowCategory}' IS NOT NULL OR h.diff -> 'cashflowCategory' IS NOT NULL
                           OR (jsonb_path_query_array(h.diff::jsonb, '$.splits[0][*].category')
                                 <> jsonb_path_query_array(h.diff::jsonb, '$.splits[1][*].category')
                               AND NOT (h.diff::jsonb #> '{splits,0}' = '[]'::jsonb
                                 AND jsonb_path_query_array(h.diff::jsonb, '$.splits[1][*].category') = jsonb_build_array(category.id::text))))
                    ORDER BY h.created_at DESC FETCH FIRST 1 ROW WITH TIES
                ) latest
            ) assignment ON TRUE
            UNION ALL
            SELECT tx.id, tx.occurred_at, tx.description, tx.amount, tx.currency, tx.direction,
                   FALSE, FALSE, FALSE, TRUE, evaluation.no_category_match, evaluation.category_conflict
            FROM (
                SELECT e.transaction_id, bool_or(e.no_category_match) AS no_category_match,
                       bool_or(e.category_conflict) AS category_conflict
                FROM cash_auto_rule_evaluation e
                WHERE e.company_id = :company AND e.observed_on >= :start AND e.observed_on < :end
                GROUP BY e.transaction_id
            ) evaluation
            JOIN cash_transaction tx ON tx.id = evaluation.transaction_id AND tx.company_id = :company
        )
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param list<string> $ruleIds
     *
     * @return array<string, array<int, CashAutoRuleQualityCounts>> по правилу и убывающей версии
     */
    public function summarize(string $companyId, array $ruleIds, CashAutoRuleQualityPeriod $period): array
    {
        if ([] === $ruleIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(self::FACTS.<<<'SQL'

            SELECT rule_id, revision, count(*) FILTER (WHERE assigned) AS assigned,
                   count(*) FILTER (WHERE corrected) AS corrected, count(*) FILTER (WHERE conflicts) AS conflicts,
                   count(*) FILTER (WHERE confirmed) AS confirmed, count(*) FILTER (WHERE unknown) AS unknown,
                   count(*) FILTER (WHERE matched) AS matched
            FROM facts
            GROUP BY rule_id, revision ORDER BY rule_id, revision DESC
            SQL,
            $this->parameters($companyId, $ruleIds, $period),
            ['rules' => ArrayParameterType::STRING],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['rule_id']][(int) $row['revision']] = new CashAutoRuleQualityCounts(
                (int) $row['assigned'], (int) $row['corrected'], (int) $row['conflicts'],
                (int) $row['confirmed'], (int) $row['unknown'], (int) $row['matched'],
            );
        }

        return $result;
    }

    /** @return list<string> */
    public function correctedTransactionIds(string $companyId, string $ruleId, int $revision, CashAutoRuleQualityPeriod $period): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn(
            self::ASSIGNMENTS.' SELECT transaction_id FROM applications WHERE revision = :revision AND corrected',
            $this->parameters($companyId, [$ruleId], $period) + ['revision' => $revision],
            ['rules' => ArrayParameterType::STRING],
        ));
    }

    /** @return Pagerfanta<array{id: string, occurred_at: string, description: ?string, amount: string, currency: string}> */
    public function operations(string $companyId, string $ruleId, int $revision, CashAutoRuleQualityMetric $metric, CashAutoRuleQualityPeriod $period, int $page): Pagerfanta
    {
        $where = ' FROM facts WHERE revision = :revision AND '.$metric->value;
        $params = $this->parameters($companyId, [$ruleId], $period) + ['revision' => $revision];
        $types = ['rules' => ArrayParameterType::STRING];

        return Pagerfanta::createForCurrentPageWithMaxPerPage(new CallbackAdapter(
            fn (): int => max(0, (int) $this->connection->fetchOne(self::FACTS.' SELECT count(*)'.$where, $params, $types)),
            fn (int $offset, int $limit): array => $this->connection->fetchAllAssociative(
                self::FACTS.' SELECT tx.id, tx.occurred_at, tx.description, tx.amount, tx.currency FROM (SELECT transaction_id'.$where.') matches
                    JOIN cash_transaction tx ON tx.id = matches.transaction_id AND tx.company_id = :company
                    ORDER BY tx.occurred_at DESC, tx.id LIMIT :limit OFFSET :offset',
                $params + ['limit' => $limit, 'offset' => $offset],
                $types,
            ),
        ), $page, 50);
    }

    /**
     * Первый вызов обработчика может открыть наблюдение между двумя чтениями.
     *
     * @phpstan-impure
     */
    public function observedSince(string $companyId): ?\DateTimeImmutable
    {
        $at = $this->connection->fetchOne('SELECT started_at FROM cash_auto_rule_observation WHERE company_id = ?', [$companyId]);

        return is_string($at) ? new \DateTimeImmutable($at) : null;
    }

    /** @return list<CashAutoRuleCoverage> */
    public function coverage(string $companyId, CashAutoRuleQualityPeriod $period): array
    {
        $rows = $this->connection->fetchAllAssociative(self::OPERATION_FACTS.<<<'SQL'

            SELECT currency, direction, count(*) FILTER (WHERE eligible) AS eligible, count(*) FILTER (WHERE covered) AS covered,
                   count(*) FILTER (WHERE unattributed) AS unattributed,
                   count(*) FILTER (WHERE observed) AS observed,
                   count(*) FILTER (WHERE no_match) AS no_match,
                   count(*) FILTER (WHERE category_conflict) AS category_conflict,
                   coalesce(sum(amount) FILTER (WHERE eligible), 0)::numeric(24,2) AS eligible_amount,
                   coalesce(sum(amount) FILTER (WHERE covered), 0)::numeric(24,2) AS covered_amount
            FROM operation_facts
            GROUP BY currency, direction
            ORDER BY currency, direction
            SQL,
            $this->operationParameters($companyId, $period),
        );

        return array_map(static fn (array $row): CashAutoRuleCoverage => new CashAutoRuleCoverage(
            (string) $row['currency'], CashDirection::from((string) $row['direction']),
            (int) $row['eligible'], (int) $row['covered'], (int) $row['unattributed'], (int) $row['observed'],
            (int) $row['no_match'], (int) $row['category_conflict'],
            (string) $row['eligible_amount'], (string) $row['covered_amount'],
        ), $rows);
    }

    /** @return Pagerfanta<array{id: string, occurred_at: string, description: ?string, amount: string, currency: string}> */
    public function coverageOperations(
        string $companyId,
        CashAutoRuleQualityPeriod $period,
        CashAutoRuleCoverageMetric $metric,
        int $page,
        ?string $currency = null,
        ?CashDirection $direction = null,
    ): Pagerfanta {
        $where = ' FROM operation_facts WHERE '.$metric->value;
        $params = $this->operationParameters($companyId, $period);
        if (null !== $currency) {
            $where .= ' AND currency = :currency';
            $params['currency'] = $currency;
        }
        if (null !== $direction) {
            $where .= ' AND direction = :direction';
            $params['direction'] = $direction->value;
        }

        return Pagerfanta::createForCurrentPageWithMaxPerPage(new CallbackAdapter(
            fn (): int => max(0, (int) $this->connection->fetchOne(self::OPERATION_FACTS.' SELECT count(*)'.$where, $params)),
            fn (int $offset, int $limit): array => $this->connection->fetchAllAssociative(
                self::OPERATION_FACTS.' SELECT id, occurred_at, description, amount, currency'.$where.' ORDER BY occurred_at DESC, id LIMIT :limit OFFSET :offset',
                $params + ['limit' => $limit, 'offset' => $offset],
            ),
        ), $page, 50);
    }

    /** @return array<string, string> */
    private function operationParameters(string $companyId, CashAutoRuleQualityPeriod $period): array
    {
        return [
            'company' => $companyId, 'class' => CashTransaction::class,
            'start' => $period->from->format('Y-m-d'), 'end' => $period->to->modify('+1 day')->format('Y-m-d'),
            'unallocated' => CashflowCategory::CODE_UNALLOCATED, 'legacyUnallocated' => CashflowCategory::SYSTEM_UNALLOCATED,
        ];
    }

    public function hasCompleteEvaluationWindow(string $companyId, CashAutoRuleQualityPeriod $period): bool
    {
        if ($period->to >= new \DateTimeImmutable('today')) {
            return false;
        }

        return (bool) $this->connection->fetchOne(
            <<<'SQL'
                SELECT EXISTS (
                    SELECT 1 FROM cash_auto_rule_evaluation WHERE company_id = :company AND observed_on < :start
                ) AND (
                    SELECT count(DISTINCT observed_on) FROM cash_auto_rule_evaluation
                    WHERE company_id = :company AND observed_on BETWEEN :start AND :end
                ) = CAST(:end AS date) - CAST(:start AS date) + 1
                SQL,
            ['company' => $companyId, 'start' => $period->from->format('Y-m-d'), 'end' => $period->to->format('Y-m-d')],
        );
    }

    /** @phpstan-impure New evaluation can arrive between calls. */
    public function evaluationObservedSince(string $companyId): ?\DateTimeImmutable
    {
        $at = $this->connection->fetchOne('SELECT min(observed_on) FROM cash_auto_rule_evaluation WHERE company_id = ?', [$companyId]);

        return is_string($at) ? new \DateTimeImmutable($at) : null;
    }

    /**
     * @param list<string> $rules
     *
     * @return array{company: string, rules: list<string>, class: string, start: string, end: string, unallocated: string, legacyUnallocated: string}
     */
    private function parameters(string $companyId, array $rules, CashAutoRuleQualityPeriod $period): array
    {
        return [
            'company' => $companyId,
            'rules' => $rules,
            'class' => CashTransaction::class,
            'start' => $period->from->format('Y-m-d'),
            'end' => $period->to->modify('+1 day')->format('Y-m-d'),
            'unallocated' => CashflowCategory::CODE_UNALLOCATED,
            'legacyUnallocated' => CashflowCategory::SYSTEM_UNALLOCATED,
        ];
    }
}
