<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashCategoryAiCheckStats;
use App\Cash\Application\DTO\CashCategoryMateriality;
use App\Cash\Application\DTO\CashCategoryMonthTotal;
use App\Cash\Application\DTO\CashCategoryReviewAccuracy;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Review\CashCategoryMaterialitySource;
use App\Cash\Enum\Review\CashCategoryReviewItemKind;
use App\Cash\Enum\Review\CashCategoryReviewReason as Reason;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Enum\Review\CashCategorySource as Source;
use App\Cash\Enum\Transaction\CashDirection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * Данные проверки статей ДДС (docs/tasks/cash-category-review/plan.md §2, docs/tasks/cash-category-monthly-review).
 *
 * Проверка — операции календарного месяца и опоздавшие: операции других, уже закрытых месяцев,
 * созданные, восстановленные, перенесённые датой или со сменой статьи после последнего закрытия.
 * Не входят: удалённые, переводы, операции закрытого периода (статью там не поменять).
 * SQL отдаёт признаки, причины очереди и выборку считает PHP.
 */
final readonly class CashCategoryReviewQuery
{
    /** Число месяца, с которого незакрытая проверка прошлого месяца — повод напомнить. */
    public const REMIND_FROM_DAY = 6;
    public const SAMPLE_PER_SOURCE = 5;
    public const ACCURACY_DAYS = 100;
    private const COMMIT_LAG_MINUTES = 60;
    private const TOTALS_MONTHS = 3;
    private const TOTALS_LIMIT = 10;
    private const COUNTERPARTY_HISTORY_DAYS = 90;
    private const COUNTERPARTY_MIN_HISTORY = 3;
    private const MATERIALITY_MONTHS = 3;
    private const CATCH_ALL_PATTERN = '/^\s*проч(ие|ее|ий|ая)(\s|$)/iu';

    /** Запись истории, меняющая статью: правка поля, разбивка, автоправило, ИИ, создание. */
    private const CATEGORY_AUDIT = <<<'SQL'
        (a.action = 'CREATE'
            OR jsonb_exists(COALESCE(a.diff::jsonb, '{}'::jsonb), 'cashflowCategory')
            OR jsonb_exists(COALESCE(a.diff::jsonb, '{}'::jsonb), 'splits')
            OR a.diff::jsonb #> '{changes,cashflowCategory}' IS NOT NULL)
        SQL;

    /** A current verdict, with tx.id, tx.cashflow_category_id and company-scoped audit. */
    public const CURRENT_VERDICT = <<<'SQL'
        EXISTS (
            SELECT 1 FROM cash_category_review_item i
            WHERE i.company_id = :companyId AND i.transaction_id = tx.id
              AND i.category_after_id = tx.cashflow_category_id
              AND NOT EXISTS (
                  SELECT 1 FROM audit_log a
                  WHERE a.company_id = :companyId AND a.entity_class = :cashTransactionClass
                    AND a.entity_id = tx.id::text AND a.created_at > i.decided_at
                    AND (a.diff::jsonb -> 'cashflowCategory' IS NOT NULL
                      OR a.diff::jsonb #> '{changes,cashflowCategory}' IS NOT NULL
                      -- При первом зеркалировании подтверждённая статья сохраняется.
                      OR (jsonb_path_query_array(a.diff::jsonb, '$.splits[0][*].category')
                            <> jsonb_path_query_array(a.diff::jsonb, '$.splits[1][*].category')
                          AND NOT (a.diff::jsonb #> '{splits,0}' = '[]'::jsonb
                            AND jsonb_path_query_array(a.diff::jsonb, '$.splits[1][*].category') = jsonb_build_array(tx.cashflow_category_id::text))))
              )
        )
        SQL;

    /** Закрытая проверка месяца; недельные проверки до 12.2026 месяц не закрывают. */
    private const MONTHLY_REVIEW = "r.company_id = :companyId AND r.period_from = date_trunc('month', r.period_from)
        AND r.period_to = r.period_from + interval '1 month' - interval '1 second'";

    public function __construct(private Connection $connection)
    {
    }

    /**
     * История последнего назначения колонки. Разбивка на несколько статей не имеет одной статьи для объяснения.
     *
     * @return array<string, mixed>|null
     */
    public function latestAssignment(string $companyId, string $transactionId, string $categoryId): ?array
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT a.actor_user_id, a.created_at, a.diff FROM audit_log a
                WHERE a.company_id = :company AND a.entity_class = :class AND a.entity_id = :tx
                  AND (a.action = 'CREATE' OR jsonb_exists(a.diff::jsonb, 'cashflowCategory')
                      OR a.diff::jsonb #> '{changes,cashflowCategory}' IS NOT NULL
                      OR (a.diff::jsonb #>> '{splits,1,0,source}' = 'manual'
                          AND jsonb_typeof(a.diff::jsonb #> '{splits,1}') = 'array'
                          AND a.diff::jsonb #> '{splits,1,1}' IS NULL
                          AND (a.diff::jsonb #>> '{splits,0,0,source}' IS DISTINCT FROM 'manual'
                              OR a.diff::jsonb #>> '{splits,0,0,category}' IS DISTINCT FROM a.diff::jsonb #>> '{splits,1,0,category}'
                              OR a.diff::jsonb #> '{splits,0,1}' IS NOT NULL)))
                ORDER BY a.created_at DESC, a.id DESC LIMIT 1
                SQL,
            ['company' => $companyId, 'tx' => $transactionId, 'class' => CashTransaction::class],
        );
        if (false === $row || null === $row['diff']) {
            return null;
        }
        $diff = json_decode((string) $row['diff'], true, flags: \JSON_THROW_ON_ERROR);
        $field = $diff['cashflowCategory'] ?? null;
        $after = $diff['changes']['cashflowCategory']['after'] ?? (\is_array($field) ? ($field['after'] ?? $field[1] ?? null) : $field) ?? $diff['splits'][1][0]['category'] ?? null;
        if ($categoryId !== $after) {
            return null;
        }
        $rule = $diff['autoRules']['cashflowCategory'] ?? null;
        $ai = isset($diff['aiSuggestion']['cashflowCategory']['id']);

        return [
            'source' => null !== $rule ? 'rule' : ($ai ? 'ai' : 'manual'),
            'actor_id' => $row['actor_user_id'],
            'assigned_at' => (new \DateTimeImmutable((string) $row['created_at']))->format(\DATE_ATOM),
            'rule_id' => $rule['id'] ?? null,
            'revision' => $rule['revision'] ?? null,
            'definition' => $diff['autoRuleDefinitions']['cashflowCategory'] ?? null,
        ];
    }

    /** Подтверждение защищает текущее назначение, в том числе после закрытия проверки месяца. */
    public function hasCurrentVerdict(string $companyId, string $transactionId, string $categoryId): bool
    {
        return isset($this->currentVerdicts($companyId, [$transactionId => $categoryId])[$transactionId]);
    }

    /**
     * @param array<string, string> $categoriesByTransaction
     *
     * @return array<string, true>
     */
    public function currentVerdicts(string $companyId, array $categoriesByTransaction): array
    {
        if ([] === $categoriesByTransaction) {
            return [];
        }

        $ids = $this->connection->fetchFirstColumn(
            <<<'SQL'
                SELECT x.tx
                FROM json_each_text(CAST(:categories AS json)) AS x(tx, category)
                CROSS JOIN LATERAL (VALUES (CAST(x.tx AS uuid), CAST(x.category AS uuid))) tx(id, cashflow_category_id)
                WHERE
                SQL
                .' '.self::CURRENT_VERDICT,
            ['companyId' => $companyId, 'categories' => json_encode($categoriesByTransaction, \JSON_THROW_ON_ERROR), 'cashTransactionClass' => CashTransaction::class],
        );

        return array_fill_keys(array_map('strval', $ids), true);
    }

    public function isClosed(string $companyId, CashCategoryReviewMonth $month): bool
    {
        Assert::uuid($companyId);

        return (bool) $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM cash_category_review r WHERE '.self::MONTHLY_REVIEW.' AND r.period_from = :start)',
            ['companyId' => $companyId, 'start' => $month->start->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Порог: ручной из настройки, иначе 1% среднего месячного оборота RUB за 3 полных месяца
     * (2 значащие цифры), иначе — истории меньше 3 месяцев — топ по сумме.
     */
    public function materiality(string $companyId, \DateTimeImmutable $now): CashCategoryMateriality
    {
        Assert::uuid($companyId);
        $historyFrom = $now->modify('first day of this month')->setTime(0, 0)->modify(sprintf('-%d months', self::MATERIALITY_MONTHS));
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT
                    (SELECT materiality_threshold FROM cash_category_review_setting WHERE company_id = :companyId) AS manual,
                    (SELECT CASE WHEN t.first_at <= :historyFrom AND t.turnover > 0
                                 THEN round(t.turnover / 300, 1 - floor(log(t.turnover / 300))::int) END
                     FROM (SELECT (SELECT min(f.occurred_at) FROM cash_transaction f
                                   WHERE f.company_id = :companyId AND f.deleted_at IS NULL) AS first_at,
                                  (SELECT sum(tx.amount) FROM cash_transaction tx
                                   WHERE tx.company_id = :companyId AND tx.deleted_at IS NULL AND tx.currency = 'RUB'
                                     AND tx.is_transfer = false
                                     AND tx.occurred_at >= :historyFrom AND tx.occurred_at < :monthStart) AS turnover) t) AS auto
                SQL,
            [
                'companyId' => $companyId,
                'historyFrom' => $historyFrom->format('Y-m-d'),
                'monthStart' => $now->modify('first day of this month')->format('Y-m-d'),
            ],
        );
        $manual = is_array($row) && null !== $row['manual'] ? self::money($row['manual']) : null;
        $auto = is_array($row) && null !== $row['auto'] ? self::money($row['auto']) : null;

        return match (true) {
            null !== $manual => new CashCategoryMateriality($manual, CashCategoryMaterialitySource::MANUAL, $auto),
            null !== $auto => new CashCategoryMateriality($auto, CashCategoryMaterialitySource::AUTO, $auto),
            default => new CashCategoryMateriality(null, CashCategoryMaterialitySource::TOP, null),
        };
    }

    /**
     * Очередь, выборка и операции с вердиктом за месяц.
     *
     * Опоздавшие считаются с запасом в час до закрытия: `created_at` операции и записи истории назначаются
     * до commit, поэтому импорт, закоммиченный после закрытия, иначе выпал бы из всех проверок.
     * ponytail: запас вместо общей блокировки писателей; транзакция записи длиннее часа всё ещё выпадет.
     *
     * @return list<CashCategoryReviewRow>
     */
    public function rows(string $companyId, CashCategoryReviewMonth $month, CashCategoryMateriality $materiality): array
    {
        Assert::uuid($companyId);
        $lastClosed = $this->connection->fetchOne('SELECT max(closed_at) FROM cash_category_review WHERE company_id = :companyId', ['companyId' => $companyId]);
        $lateSince = is_string($lastClosed) ? (new \DateTimeImmutable($lastClosed))->modify(sprintf('-%d minutes', self::COMMIT_LAG_MINUTES)) : null;
        $records = $this->connection->fetchAllAssociative(
            'WITH period_ids AS (
                SELECT tx.id FROM cash_transaction tx
                WHERE tx.company_id = :companyId AND tx.occurred_at >= :monthStart AND tx.occurred_at < :nextMonth
                UNION
                SELECT tx.id FROM cash_transaction tx
                WHERE tx.company_id = :companyId AND tx.created_at > CAST(:lateSince AS timestamp)
                UNION
                SELECT a.entity_id::uuid FROM audit_log a
                WHERE a.company_id = :companyId AND a.entity_class = :entityClass
                  AND a.created_at > CAST(:lateSince AS timestamp)
                  AND ('.self::CATEGORY_AUDIT.' OR a.action = \'RESTORE\' OR jsonb_exists(COALESCE(a.diff::jsonb, \'{}\'::jsonb), \'occurredAt\'))
            ),
            -- Частая статья каждого контрагента одним проходом: на каждую операцию месяца история не перечитывается.
            usual AS MATERIALIZED (
                SELECT DISTINCT ON (t.counterparty_id) t.counterparty_id, t.category_id, t.cnt, t.total
                FROM (SELECT h.counterparty_id, h.cashflow_category_id AS category_id, count(*) AS cnt,
                             sum(count(*)) OVER (PARTITION BY h.counterparty_id) AS total
                      FROM cash_transaction h
                      JOIN "cashflow_categories" hc ON hc.id = h.cashflow_category_id AND hc.company_id = :companyId
                      WHERE h.company_id = :companyId AND h.counterparty_id IS NOT NULL
                        AND h.deleted_at IS NULL AND h.is_transfer = false
                        AND h.occurred_at >= :historyFrom AND h.occurred_at < :monthStart
                        AND (hc.system_code IS NULL OR hc.system_code NOT IN (:unallocatedCodes))
                      GROUP BY h.counterparty_id, h.cashflow_category_id) t
                ORDER BY t.counterparty_id, t.cnt DESC, t.category_id
            )
            SELECT tx.id, tx.occurred_at, tx.amount, tx.currency, tx.direction, tx.description,
                   tx.counterparty_id, COALESCE(cp.display_name, cp.name) AS counterparty_name,
                   tx.cashflow_category_id AS category_id, cat.name AS category_name, cat.system_code, cat.operation_type,
                   splits.cnt AS split_count, splits.source AS split_source,
                   actor.actor_user_id, actor.created_at AS category_changed_at,
                   auto_audit.is_ai,
                   sug.status AS ai_status, sug.category_id AS ai_category_id, ai_cat.name AS ai_category_name,
                   sug.confidence AS ai_confidence, sug.decided_by_user_id AS ai_decided_by,
                   ai_check.transaction_id AS check_id, ai_check.ai_category_id AS check_category_id,
                   check_cat.name AS check_category_name, ai_check.confidence AS check_confidence,
                   -- Статью назначали после принятия подсказки (запись истории на минуту позже решения): уже не ИИ.
                   -- ponytail: окно в минуту вместо ссылки истории на подсказку; хватает, пока принятие и запись — один flush.
                   (sug.decided_at IS NOT NULL AND EXISTS (
                       SELECT 1 FROM audit_log a
                       WHERE a.company_id = :companyId AND a.entity_class = :entityClass AND a.entity_id = tx.id::text
                         AND a.created_at > sug.decided_at + interval \'1 minute\'
                         AND (jsonb_exists(COALESCE(a.diff::jsonb, \'{}\'::jsonb), \'cashflowCategory\')
                              OR a.diff::jsonb #> \'{changes,cashflowCategory}\' IS NOT NULL
                              OR a.diff::jsonb #> \'{autoRules,cashflowCategory}\' IS NOT NULL))) AS reassigned_after_ai,
                   usual.category_id AS usual_category_id, usual_cat.name AS usual_category_name,
                   -- Опоздавшая сама лежит в окне истории: свидетельством о себе она не считается.
                   usual.cnt - CASE WHEN own.in_history AND tx.cashflow_category_id = usual.category_id THEN 1 ELSE 0 END AS usual_cnt,
                   usual.total - CASE WHEN own.in_history THEN 1 ELSE 0 END AS usual_total,
                   EXISTS (SELECT 1 FROM cash_transaction h
                           WHERE h.company_id = :companyId AND h.counterparty_id = tx.counterparty_id
                             AND h.id <> tx.id AND h.deleted_at IS NULL AND h.is_transfer = false
                             AND h.occurred_at < tx.occurred_at) AS has_prior,
                   item.kind AS item_kind, item.reasons AS item_reasons, item.source AS item_source,
                   item.category_before_id AS item_category_before_id, item.category_after_id AS item_category_after_id, item.verdict AS item_verdict,
                   item.decided_at AS item_decided_at,
                   (item.id IS NOT NULL) AS has_item,
                   (SELECT max(i.decided_at) FROM cash_category_review_item i
                    WHERE i.company_id = :companyId AND i.transaction_id = tx.id AND i.review_id IS NOT NULL) AS last_reviewed_at
            FROM period_ids p
            JOIN cash_transaction tx ON tx.id = p.id AND tx.company_id = :companyId
            JOIN "companies" company ON company.id = tx.company_id
            LEFT JOIN "cashflow_categories" cat ON cat.id = tx.cashflow_category_id AND cat.company_id = :companyId
            LEFT JOIN "counterparty" cp ON cp.id = tx.counterparty_id AND cp.company_id = :companyId
            LEFT JOIN LATERAL (
                SELECT count(*) AS cnt, (array_agg(s.source ORDER BY s.amount DESC, s.id))[1] AS source
                FROM cash_transaction_split s WHERE s.cash_transaction_id = tx.id
            ) splits ON true
            LEFT JOIN LATERAL (
                SELECT a.actor_user_id, a.created_at FROM audit_log a
                WHERE a.company_id = :companyId AND a.entity_class = :entityClass AND a.entity_id = tx.id::text
                  AND '.self::CATEGORY_AUDIT.'
                ORDER BY a.created_at DESC LIMIT 1
            ) actor ON true
            LEFT JOIN LATERAL (
                SELECT a.diff::jsonb #> \'{aiSuggestion,cashflowCategory}\' IS NOT NULL AS is_ai FROM audit_log a
                WHERE a.company_id = :companyId AND a.entity_class = :entityClass AND a.entity_id = tx.id::text
                  AND (a.diff::jsonb #> \'{autoRules,cashflowCategory}\' IS NOT NULL
                       OR a.diff::jsonb #> \'{aiSuggestion,cashflowCategory}\' IS NOT NULL)
                ORDER BY a.created_at DESC LIMIT 1
            ) auto_audit ON true

            LEFT JOIN LATERAL (
                SELECT s.status, s.category_id, s.confidence, s.decided_by_user_id, s.decided_at FROM cash_category_suggestion s
                WHERE s.company_id = :companyId AND s.transaction_id = tx.id AND s.category_id IS NOT NULL
                  AND s.status IN (\'suggested\', \'accepted\', \'auto_applied\')
                ORDER BY s.requested_at DESC LIMIT 1
            ) sug ON true
            LEFT JOIN cash_category_ai_check ai_check
                ON ai_check.transaction_id = tx.id AND ai_check.company_id = :companyId AND ai_check.answered_at IS NOT NULL
                AND ai_check.checked_category_id = tx.cashflow_category_id
            LEFT JOIN "cashflow_categories" check_cat ON check_cat.id = ai_check.ai_category_id AND check_cat.company_id = :companyId
            LEFT JOIN "cashflow_categories" ai_cat ON ai_cat.id = sug.category_id AND ai_cat.company_id = :companyId
            CROSS JOIN LATERAL (
                SELECT tx.occurred_at >= :historyFrom AND tx.occurred_at < :monthStart AND cat.id IS NOT NULL
                       AND (cat.system_code IS NULL OR cat.system_code NOT IN (:unallocatedCodes)) AS in_history
            ) own
            LEFT JOIN usual ON usual.counterparty_id = tx.counterparty_id
            LEFT JOIN "cashflow_categories" usual_cat ON usual_cat.id = usual.category_id AND usual_cat.company_id = :companyId
            LEFT JOIN cash_category_review_item item
                ON item.transaction_id = tx.id AND item.review_id IS NULL AND item.company_id = :companyId
            WHERE tx.deleted_at IS NULL AND tx.is_transfer = false
              AND (tx.occurred_at >= :monthStart AND tx.occurred_at < :nextMonth
                   OR EXISTS (SELECT 1 FROM cash_category_review r
                              WHERE '.self::MONTHLY_REVIEW.'
                                AND tx.occurred_at >= r.period_from AND tx.occurred_at <= r.period_to))
              AND (company.finance_lock_before IS NULL OR tx.occurred_at >= company.finance_lock_before)
            ORDER BY tx.occurred_at DESC, tx.id',
            [
                'companyId' => $companyId,
                'entityClass' => CashTransaction::class,
                'monthStart' => $month->start->format('Y-m-d'),
                'nextMonth' => $month->next()->format('Y-m-d'),
                'lateSince' => $lateSince?->format('Y-m-d H:i:s'),
                'historyFrom' => $month->start->modify(sprintf('-%d days', self::COUNTERPARTY_HISTORY_DAYS))->format('Y-m-d'),
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING],
        );

        // Уже проверенные и не изменённые — до топа и выборки, иначе они занимают места и затем исчезают.
        $records = array_values(array_filter($records, fn (array $record): bool => (bool) $record['has_item'] || !$this->reviewedAndUnchanged($record)));
        $topIds = null === $materiality->threshold ? $this->topByAmount($records) : [];
        $seed = $month->key();
        $candidates = [];
        foreach ($records as $record) {
            // Перепроверка — свежий ответ именно о текущей статье: он вытесняет старую подсказку.
            $checked = null !== $record['check_id'];
            $record['opinion_category_id'] = $checked ? $record['check_category_id'] : $record['ai_category_id'];
            $record['opinion_category_name'] = $checked ? $record['check_category_name'] : $record['ai_category_name'];
            $record['opinion_confidence'] = $checked ? $record['check_confidence'] : $record['ai_confidence'];
            $reasons = $this->reasons($record, $materiality->threshold, $topIds);
            $source = $this->isUndone($record) ? Source::from((string) $record['item_source']) : $this->source($record);
            $candidates[] = [$record, $reasons, $source];
        }

        // Выборка: детерминированный порядок от месяца — та же между открытиями экрана.
        $sampleIds = [];
        $sampleItems = [];
        $bySource = [];
        foreach ($candidates as [$record, $reasons, $source]) {
            $itemKind = $record['item_kind'];
            // Решённая строка выборки остаётся в корзине своего источника на момент первого решения:
            // исправление делает статью ручной, но не должно добавлять в выборку новую строку.
            if (CashCategoryReviewItemKind::SAMPLE->value === $itemKind) {
                $bySource[(string) $record['item_source']][(string) $record['id']] = md5($record['id'].$seed);
                $sampleItems[(string) $record['id']] = true;
            } elseif (null === $itemKind && [] === $reasons && Source::NONE !== $source) {
                $bySource[$source->value][(string) $record['id']] = md5($record['id'].$seed);
            }
        }
        foreach ($bySource as $hashes) {
            asort($hashes, \SORT_STRING);
            // Решённые строки держат свои места: новая операция с меньшим хешем не вытесняет их и не раздувает выборку.
            $decided = array_keys(array_intersect_key($hashes, $sampleItems));
            $free = array_diff(array_keys($hashes), $decided);
            foreach ([...$decided, ...array_slice($free, 0, max(0, self::SAMPLE_PER_SOURCE - count($decided)))] as $id) {
                $sampleIds[$id] = true;
            }
        }

        $rows = [];
        foreach ($candidates as [$record, $reasons, $source]) {
            $id = (string) $record['id'];
            $hasItem = (bool) $record['has_item'];
            if ([] === $reasons && !isset($sampleIds[$id]) && !$hasItem) {
                continue;
            }
            if ($hasItem) {
                // Причины первого решения остаются видны и после исправления, которое их сняло.
                $reasons = $this->mergeReasons($this->itemReasons($record), $reasons);
            }
            $kind = [] !== $reasons ? CashCategoryReviewItemKind::QUEUE : CashCategoryReviewItemKind::SAMPLE;
            $verdict = $hasItem && $this->verdictStillValid($record)
                ? CashCategoryReviewVerdict::from((string) $record['item_verdict'])
                : null;
            $rows[] = new CashCategoryReviewRow(
                transactionId: $id,
                occurredAt: new \DateTimeImmutable((string) $record['occurred_at']),
                amount: (string) $record['amount'],
                currency: (string) $record['currency'],
                direction: CashDirection::from((string) $record['direction']),
                description: null === $record['description'] ? null : (string) $record['description'],
                counterpartyId: null === $record['counterparty_id'] ? null : (string) $record['counterparty_id'],
                counterpartyName: null === $record['counterparty_name'] ? null : (string) $record['counterparty_name'],
                categoryId: null === $record['category_id'] ? null : (string) $record['category_id'],
                categoryName: null === $record['category_name'] ? null : (string) $record['category_name'],
                multiSplit: (int) $record['split_count'] > 1,
                source: $source,
                categoryActorUserId: $this->actor($record, $source),
                aiCategoryName: null === $record['opinion_category_name'] ? null : (string) $record['opinion_category_name'],
                aiConfidencePercent: null === $record['opinion_confidence'] ? null : (int) round(100 * (float) $record['opinion_confidence']),
                usualCategoryName: $this->isTypical($record) ? (string) $record['usual_category_name'] : null,
                kind: $kind,
                reasons: $reasons,
                verdict: $verdict,
                categoryChangedAt: null === $record['category_changed_at'] ? null : (string) $record['category_changed_at'],
                aiCategoryId: null === $record['opinion_category_name'] ? null : (string) $record['opinion_category_id'],
                decidedAt: null === $record['item_decided_at'] ? null : (string) $record['item_decided_at'],
                usualCategoryId: $this->isTypical($record) ? (string) $record['usual_category_id'] : null,
            );
        }

        return $rows;
    }

    /** @return list<CashCategoryReviewAccuracy> */
    public function accuracy(string $companyId, \DateTimeImmutable $now): array
    {
        Assert::uuid($companyId);
        $records = $this->connection->fetchAllAssociative(
            'SELECT i.source, count(*) AS checked, count(*) FILTER (WHERE i.verdict = :confirmed) AS confirmed
             FROM cash_category_review_item i
             JOIN cash_category_review r ON r.id = i.review_id AND r.company_id = :companyId
             WHERE i.company_id = :companyId AND i.kind = :sample AND r.closed_at >= :since
             GROUP BY i.source',
            [
                'companyId' => $companyId,
                'confirmed' => CashCategoryReviewVerdict::CONFIRMED->value,
                'sample' => CashCategoryReviewItemKind::SAMPLE->value,
                'since' => $now->modify(sprintf('-%d days', self::ACCURACY_DAYS))->format('Y-m-d H:i:s'),
            ],
        );
        $bySource = [];
        foreach ($records as $record) {
            $bySource[(string) $record['source']] = $record;
        }
        $result = [];
        foreach (Source::cases() as $source) {
            if (isset($bySource[$source->value])) {
                $result[] = new CashCategoryReviewAccuracy($source, (int) $bySource[$source->value]['checked'], (int) $bySource[$source->value]['confirmed']);
            }
        }

        return $result;
    }

    /**
     * Прошлый месяц, если его пора проверить: наступило 6-е число, проверка не закрыта, проверять есть что.
     */
    public function overdueMonth(string $companyId, \DateTimeImmutable $now): ?CashCategoryReviewMonth
    {
        Assert::uuid($companyId);
        $month = CashCategoryReviewMonth::choices($now)[0];
        if ((int) $now->format('j') < self::REMIND_FROM_DAY || $this->isClosed($companyId, $month)) {
            return null;
        }
        $hasOperations = (bool) $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM cash_transaction tx
                            JOIN "companies" company ON company.id = tx.company_id
                            WHERE tx.company_id = :companyId AND tx.deleted_at IS NULL AND tx.is_transfer = false
                              AND tx.occurred_at >= :start AND tx.occurred_at < :next
                              AND (company.finance_lock_before IS NULL OR tx.occurred_at >= company.finance_lock_before))',
            ['companyId' => $companyId, 'start' => $month->start->format('Y-m-d'), 'next' => $month->next()->format('Y-m-d')],
        );

        return $hasOperations ? $month : null;
    }

    public function aiCheckStats(string $companyId, CashCategoryReviewMonth $month): CashCategoryAiCheckStats
    {
        Assert::uuid($companyId);
        $row = $this->connection->fetchAssociative(
            'SELECT count(c.answered_at) AS checked,
                    count(*) FILTER (WHERE c.answered_at IS NOT NULL AND c.ai_category_id <> c.checked_category_id
                                       AND tx.cashflow_category_id = c.checked_category_id) AS disagreed
             FROM cash_category_ai_check c
             JOIN cash_transaction tx ON tx.id = c.transaction_id AND tx.company_id = :companyId
             WHERE c.company_id = :companyId AND tx.deleted_at IS NULL AND tx.occurred_at >= :start AND tx.occurred_at < :next',
            ['companyId' => $companyId, 'start' => $month->start->format('Y-m-d'), 'next' => $month->next()->format('Y-m-d')],
        );

        return new CashCategoryAiCheckStats((int) ($row['checked'] ?? 0), (int) ($row['disagreed'] ?? 0));
    }

    /**
     * Статьи, изменившиеся за месяц сильнее всего против среднего за три предыдущих
     * (у молодой компании — за те из них, где были операции).
     *
     * @return list<CashCategoryMonthTotal>
     */
    public function monthTotals(string $companyId, CashCategoryReviewMonth $month): array
    {
        Assert::uuid($companyId);
        $records = $this->connection->fetchAllAssociative(
            'SELECT t.name, t.direction, t.amount, t.average
             FROM (SELECT COALESCE(cat.name, \'Без статьи\') AS name, tx.direction,
                          COALESCE(sum(COALESCE(s.amount, tx.amount)) FILTER (WHERE tx.occurred_at >= :start), 0)::numeric(18, 2) AS amount,
                          round(COALESCE(sum(COALESCE(s.amount, tx.amount)) FILTER (WHERE tx.occurred_at < :start), 0)
                                / (SELECT greatest(1, count(DISTINCT date_trunc(\'month\', m.occurred_at))) FROM cash_transaction m
                                   WHERE m.company_id = :companyId AND m.deleted_at IS NULL AND m.is_transfer = false AND m.currency = \'RUB\'
                                     AND m.occurred_at >= :from AND m.occurred_at < :start), 2) AS average
                   FROM cash_transaction tx
                   LEFT JOIN cash_transaction_split s ON s.cash_transaction_id = tx.id
                   LEFT JOIN "cashflow_categories" cat
                       ON cat.id = COALESCE(s.cashflow_category_id, tx.cashflow_category_id) AND cat.company_id = :companyId
                   WHERE tx.company_id = :companyId AND tx.deleted_at IS NULL AND tx.is_transfer = false AND tx.currency = \'RUB\'
                     AND tx.occurred_at >= :from AND tx.occurred_at < :next
                   GROUP BY cat.id, cat.name, tx.direction) t
             WHERE t.amount <> t.average
             ORDER BY abs(t.amount - t.average) DESC, t.name LIMIT '.self::TOTALS_LIMIT,
            [
                'companyId' => $companyId,
                'from' => $month->start->modify(sprintf('-%d months', self::TOTALS_MONTHS))->format('Y-m-d'),
                'start' => $month->start->format('Y-m-d'),
                'next' => $month->next()->format('Y-m-d'),
            ],
        );

        return array_map(static fn (array $r): CashCategoryMonthTotal => new CashCategoryMonthTotal(
            (string) $r['name'],
            CashDirection::from((string) $r['direction']),
            self::money($r['amount']),
            self::money($r['average']),
        ), $records);
    }

    /**
     * Сумма исправленных операций по закрытым проверкам, RUB.
     *
     * @return array<string, string> по ID проверки; без исправлений проверки нет
     */
    public function correctedAmounts(string $companyId): array
    {
        Assert::uuid($companyId);
        $amounts = [];
        foreach ($this->connection->fetchAllKeyValue(
            'SELECT i.review_id, sum(tx.amount)
             FROM cash_category_review_item i
             JOIN cash_transaction tx ON tx.id = i.transaction_id AND tx.company_id = :companyId AND tx.currency = \'RUB\'
             WHERE i.company_id = :companyId AND i.review_id IS NOT NULL AND i.verdict = :corrected
             GROUP BY i.review_id',
            ['companyId' => $companyId, 'corrected' => CashCategoryReviewVerdict::CORRECTED->value],
        ) as $reviewId => $amount) {
            $amounts[(string) $reviewId] = self::money($amount);
        }

        return $amounts;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, true> $topIds
     *
     * @return list<Reason>
     */
    private function reasons(array $record, ?string $threshold, array $topIds): array
    {
        $uncategorized = $this->isUncategorized($record);
        $categoryId = $record['category_id'];
        $reasons = [];
        if ($uncategorized) {
            $reasons[] = Reason::UNCATEGORIZED;
        }
        if (!$uncategorized && null !== $record['category_name'] && 1 === preg_match(self::CATCH_ALL_PATTERN, (string) $record['category_name'])) {
            $reasons[] = Reason::CATCH_ALL;
        }
        if (!$uncategorized && in_array($record['operation_type'], ['INFLOW', 'OUTFLOW'], true) && $record['operation_type'] !== $record['direction']) {
            $reasons[] = Reason::DIRECTION_MISMATCH;
        }
        if (!$uncategorized && (int) $record['split_count'] <= 1 && $this->isTypical($record) && $record['usual_category_id'] !== $categoryId) {
            $reasons[] = Reason::COUNTERPARTY_ATYPICAL;
        }
        if (null !== $record['counterparty_id'] && !(bool) $record['has_prior']) {
            $reasons[] = Reason::NEW_COUNTERPARTY;
        }
        $isMaterial = null === $threshold
            ? isset($topIds[(string) $record['id']])
            : 'RUB' === $record['currency'] && bccomp((string) $record['amount'], $threshold, 2) >= 0;
        if ($isMaterial) {
            $reasons[] = Reason::MATERIAL;
        }
        if (!$uncategorized && null !== $record['opinion_category_id'] && $record['opinion_category_id'] !== $categoryId) {
            $reasons[] = Reason::AI_DISAGREEMENT;
        }
        if (null !== $record['last_reviewed_at'] && !$this->reviewedAndUnchanged($record)) {
            $reasons[] = Reason::CHANGED_AFTER_REVIEW;
        }

        return $reasons;
    }

    /**
     * Вердикт действует, пока статья та же и после решения не было записи истории статьи или разбивки:
     * у мультиразбивки `cashflow_category_id` — системная «Не распределено» и смену статей не отражает.
     *
     * @param array<string, mixed> $record
     */
    private function verdictStillValid(array $record): bool
    {
        return $record['item_category_after_id'] === $record['category_id']
            && (null === $record['category_changed_at']
                || new \DateTimeImmutable((string) $record['category_changed_at']) <= new \DateTimeImmutable((string) $record['item_decided_at']));
    }

    /**
     * Исправление отменено: статья снова «было». Её источник — из снимка первого решения, а не из записи истории,
     * которую сделала отмена; автор не известен.
     *
     * @param array<string, mixed> $record
     */
    private function isUndone(array $record): bool
    {
        return (bool) $record['has_item']
            && CashCategoryReviewVerdict::CORRECTED->value === $record['item_verdict']
            && $record['item_category_before_id'] === $record['category_id']
            && !$this->verdictStillValid($record);
    }

    /**
     * Операция уже проверена в закрытой проверке, и статья с тех пор не менялась.
     *
     * @param array<string, mixed> $record
     */
    private function reviewedAndUnchanged(array $record): bool
    {
        return null !== $record['last_reviewed_at']
            && (null === $record['category_changed_at']
                || new \DateTimeImmutable((string) $record['category_changed_at']) <= new \DateTimeImmutable((string) $record['last_reviewed_at']));
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return list<Reason>
     */
    private function itemReasons(array $record): array
    {
        $decoded = json_decode((string) $record['item_reasons'], true, flags: \JSON_THROW_ON_ERROR);

        return array_values(array_filter(array_map(
            static fn (mixed $value): ?Reason => is_string($value) ? Reason::tryFrom($value) : null,
            is_array($decoded) ? $decoded : [],
        )));
    }

    /**
     * @param list<Reason> $first
     * @param list<Reason> $second
     *
     * @return list<Reason>
     */
    private function mergeReasons(array $first, array $second): array
    {
        $merged = [];
        foreach ([...$first, ...$second] as $reason) {
            $merged[$reason->value] = $reason;
        }

        return array_values($merged);
    }

    /** @param array<string, mixed> $record */
    private function source(array $record): Source
    {
        return match (true) {
            $this->isUncategorized($record) => Source::NONE,
            'auto' === $record['split_source'] => (bool) $record['is_ai'] ? Source::AI_AUTO : Source::RULE,
            'import' === $record['split_source'] => Source::IMPORT,
            // Принятие засчитывается ИИ, только пока оно — последнее назначение статьи: ручной возврат к той же статье — ручной.
            'accepted' === $record['ai_status'] && $record['ai_category_id'] === $record['category_id'] && !(bool) $record['reassigned_after_ai'] => Source::AI_ACCEPTED,
            default => Source::MANUAL,
        };
    }

    /** @param array<string, mixed> $record */
    private function actor(array $record, Source $source): ?string
    {
        if ($this->isUndone($record)) {
            return null;
        }
        $actor = match ($source) {
            Source::AI_ACCEPTED => $record['ai_decided_by'],
            Source::MANUAL => $record['actor_user_id'],
            default => null,
        };

        return null === $actor ? null : (string) $actor;
    }

    /**
     * «Не распределено» без мультиразбивки: мультиразбивку человек сделал сам, колонка её только проецирует.
     *
     * @param array<string, mixed> $record
     */
    private function isUncategorized(array $record): bool
    {
        return (int) $record['split_count'] <= 1
            && (null === $record['category_id'] || in_array($record['system_code'], [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED], true));
    }

    /**
     * У контрагента устойчивая статья: не меньше 3 операций и не меньше 80% в одной статье.
     *
     * @param array<string, mixed> $record
     */
    private function isTypical(array $record): bool
    {
        $total = (int) $record['usual_total'];

        return null !== $record['usual_category_id']
            && $total >= self::COUNTERPARTY_MIN_HISTORY
            && 5 * (int) $record['usual_cnt'] >= 4 * $total;
    }

    /**
     * Порога нет — существенны 10 крупнейших операций RUB месяца.
     *
     * @param list<array<string, mixed>> $records
     *
     * @return array<string, true>
     */
    private function topByAmount(array $records): array
    {
        $rub = array_values(array_filter($records, static fn (array $r): bool => 'RUB' === $r['currency']));
        usort($rub, static fn (array $a, array $b): int => bccomp((string) $b['amount'], (string) $a['amount'], 2) ?: strcmp((string) $a['id'], (string) $b['id']));
        $ids = [];
        foreach (array_slice($rub, 0, CashCategoryMateriality::TOP_SIZE) as $r) {
            $ids[(string) $r['id']] = true;
        }

        return $ids;
    }

    private static function money(mixed $value): string
    {
        return bcadd((string) $value, '0', 2);
    }
}
