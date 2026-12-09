<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashCategoryMateriality;
use App\Cash\Application\DTO\CashCategoryReviewAccuracy;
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
 * Данные проверки статей ДДС (docs/tasks/cash-category-review/plan.md §2).
 *
 * Период — операции, созданные или со сменой статьи в (from, to], и операции с открытым вердиктом.
 * Не входят: удалённые, переводы, операции закрытого периода (статью там не поменять).
 * SQL отдаёт признаки, причины очереди и выборку считает PHP.
 */
final readonly class CashCategoryReviewQuery
{
    public const FIRST_PERIOD_DAYS = 7;
    public const OVERDUE_DAYS = 7;
    public const COMMIT_LAG_MINUTES = 60;
    public const SAMPLE_PER_SOURCE = 5;
    public const ACCURACY_DAYS = 28;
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

    public function __construct(private Connection $connection)
    {
    }

    /** Начало текущей проверки: конец последней закрытой, иначе начало дня неделю назад (одно на весь день — форма закрытия сверяет его). */
    public function periodFrom(string $companyId, \DateTimeImmutable $now): \DateTimeImmutable
    {
        Assert::uuid($companyId);
        $last = $this->connection->fetchOne(
            'SELECT max(period_to) FROM cash_category_review WHERE company_id = :companyId',
            ['companyId' => $companyId],
        );

        return is_string($last)
            ? new \DateTimeImmutable($last)
            : $now->modify(sprintf('-%d days', self::FIRST_PERIOD_DAYS))->setTime(0, 0);
    }

    /**
     * Конец периода, предлагаемый экраном: на час раньше текущей секунды. `created_at` операции и записи
     * истории назначаются до commit, поэтому импорт, закоммиченный после закрытия, мог бы оказаться целиком
     * до конца закрытого периода и выпасть из проверки.
     * ponytail: отставание вместо общей блокировки писателей; транзакция записи длиннее часа всё ещё может
     * выпасть — тогда нужна блокировка, общая для импорта, правки и закрытия.
     */
    public function periodTo(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $this->latestPeriodTo($now)->modify(sprintf('-%d minutes', self::COMMIT_LAG_MINUTES));
    }

    /** Верхняя граница конца периода из формы: предыдущая целая секунда (даты хранятся с точностью до секунды). */
    public function latestPeriodTo(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($now->format('Y-m-d H:i:s')))->modify('-1 second');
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
     * Очередь, выборка и операции с открытым вердиктом за период.
     *
     * @return list<CashCategoryReviewRow>
     */
    public function rows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, CashCategoryMateriality $materiality): array
    {
        Assert::uuid($companyId);
        $records = $this->connection->fetchAllAssociative(
            'WITH period_ids AS (
                SELECT tx.id FROM cash_transaction tx
                WHERE tx.company_id = :companyId AND tx.created_at > :from AND tx.created_at <= :to
                UNION
                SELECT a.entity_id::uuid FROM audit_log a
                WHERE a.company_id = :companyId AND a.entity_class = :entityClass
                  AND a.created_at >= :fromNext AND a.created_at < :toNext AND '.self::CATEGORY_AUDIT.'
                UNION
                SELECT i.transaction_id FROM cash_category_review_item i
                WHERE i.company_id = :companyId AND i.review_id IS NULL
            )
            SELECT tx.id, tx.occurred_at, tx.created_at, tx.amount, tx.currency, tx.direction, tx.description,
                   tx.counterparty_id, COALESCE(cp.display_name, cp.name) AS counterparty_name,
                   tx.cashflow_category_id AS category_id, cat.name AS category_name, cat.system_code, cat.operation_type,
                   splits.cnt AS split_count, splits.source AS split_source,
                   actor.actor_user_id, actor.created_at AS category_changed_at,
                   auto_audit.is_ai,
                   sug.status AS ai_status, sug.category_id AS ai_category_id, ai_cat.name AS ai_category_name,
                   sug.confidence AS ai_confidence, sug.decided_by_user_id AS ai_decided_by,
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
                   usual.cnt AS usual_cnt, usual.total AS usual_total,
                   EXISTS (SELECT 1 FROM cash_transaction h
                           WHERE h.company_id = :companyId AND h.counterparty_id = tx.counterparty_id
                             AND h.id <> tx.id AND h.deleted_at IS NULL AND h.is_transfer = false
                             AND h.occurred_at < tx.occurred_at) AS has_prior,
                   item.kind AS item_kind, item.reasons AS item_reasons, item.source AS item_source,
                   item.category_after_id AS item_category_after_id, item.verdict AS item_verdict,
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
            LEFT JOIN "cashflow_categories" ai_cat ON ai_cat.id = sug.category_id AND ai_cat.company_id = :companyId
            LEFT JOIN LATERAL (
                SELECT h.cashflow_category_id AS category_id, count(*) AS cnt, sum(count(*)) OVER () AS total
                FROM cash_transaction h
                JOIN "cashflow_categories" hc ON hc.id = h.cashflow_category_id AND hc.company_id = :companyId
                WHERE h.company_id = :companyId AND h.counterparty_id = tx.counterparty_id AND h.id <> tx.id
                  AND h.deleted_at IS NULL AND h.is_transfer = false
                  AND h.occurred_at >= :historyFrom AND h.occurred_at < :fromDate
                  AND (hc.system_code IS NULL OR hc.system_code NOT IN (:unallocatedCodes))
                GROUP BY h.cashflow_category_id
                ORDER BY cnt DESC, h.cashflow_category_id
                LIMIT 1
            ) usual ON tx.counterparty_id IS NOT NULL
            LEFT JOIN "cashflow_categories" usual_cat ON usual_cat.id = usual.category_id AND usual_cat.company_id = :companyId
            LEFT JOIN cash_category_review_item item
                ON item.transaction_id = tx.id AND item.review_id IS NULL AND item.company_id = :companyId
            WHERE tx.deleted_at IS NULL AND tx.is_transfer = false
              AND (company.finance_lock_before IS NULL OR tx.occurred_at >= company.finance_lock_before)
            ORDER BY tx.occurred_at DESC, tx.id',
            [
                'companyId' => $companyId,
                'entityClass' => CashTransaction::class,
                'from' => $from->format('Y-m-d H:i:s'),
                'to' => $to->format('Y-m-d H:i:s'),
                // История пишется с микросекундами: границы периода — целые секунды, как у остальных дат.
                'fromNext' => $from->modify('+1 second')->format('Y-m-d H:i:s'),
                'toNext' => $to->modify('+1 second')->format('Y-m-d H:i:s'),
                // История контрагента — по дате операции, а не загрузки: у только что загруженной истории она тоже есть.
                'historyFrom' => $from->modify(sprintf('-%d days', self::COUNTERPARTY_HISTORY_DAYS))->format('Y-m-d'),
                'fromDate' => $from->format('Y-m-d'),
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING],
        );

        // Уже проверенные и не изменённые — до топа и выборки, иначе они занимают места и затем исчезают.
        $records = array_values(array_filter($records, fn (array $record): bool => (bool) $record['has_item'] || !$this->reviewedAndUnchanged($record)));
        $topIds = null === $materiality->threshold ? $this->topByAmount($records) : [];
        $seed = $from->format('Y-m-d H:i:s');
        $candidates = [];
        foreach ($records as $record) {
            $reasons = $this->reasons($record, $from, $materiality->threshold, $topIds);
            $source = $this->source($record);
            $candidates[] = [$record, $reasons, $source];
        }

        // Выборка: детерминированный порядок от начала периода — та же между открытиями экрана.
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
                counterpartyName: null === $record['counterparty_name'] ? null : (string) $record['counterparty_name'],
                categoryId: null === $record['category_id'] ? null : (string) $record['category_id'],
                categoryName: null === $record['category_name'] ? null : (string) $record['category_name'],
                multiSplit: (int) $record['split_count'] > 1,
                source: $source,
                categoryActorUserId: $this->actor($record, $source),
                aiCategoryName: null === $record['ai_category_name'] ? null : (string) $record['ai_category_name'],
                aiConfidencePercent: null === $record['ai_confidence'] ? null : (int) round(100 * (float) $record['ai_confidence']),
                usualCategoryName: $this->isTypical($record) ? (string) $record['usual_category_name'] : null,
                kind: $kind,
                reasons: $reasons,
                verdict: $verdict,
                categoryChangedAt: null === $record['category_changed_at'] ? null : (string) $record['category_changed_at'],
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
     * Сколько дней проверка не закрыта, если дольше срока; null — в срок или проверять нечего.
     */
    public function overdueDays(string $companyId, \DateTimeImmutable $now): ?int
    {
        Assert::uuid($companyId);
        $lastClosed = $this->connection->fetchOne(
            'SELECT max(closed_at) FROM cash_category_review WHERE company_id = :companyId',
            ['companyId' => $companyId],
        );
        if (is_string($lastClosed)) {
            $days = (int) (new \DateTimeImmutable($lastClosed))->diff($now)->days;

            return $days > self::OVERDUE_DAYS ? $days : null;
        }
        // Проверок не было: напоминать, только если есть что проверять.
        $since = $now->modify(sprintf('-%d days', self::FIRST_PERIOD_DAYS));
        $hasRecent = (bool) $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM cash_transaction WHERE company_id = :companyId AND deleted_at IS NULL AND created_at > :since)',
            ['companyId' => $companyId, 'since' => $since->format('Y-m-d H:i:s')],
        );

        return $hasRecent ? self::OVERDUE_DAYS + 1 : null;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, true> $topIds
     *
     * @return list<Reason>
     */
    private function reasons(array $record, \DateTimeImmutable $from, ?string $threshold, array $topIds): array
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
        if (null !== $record['counterparty_id'] && !(bool) $record['has_prior'] && new \DateTimeImmutable((string) $record['created_at']) > $from) {
            $reasons[] = Reason::NEW_COUNTERPARTY;
        }
        $isMaterial = null === $threshold
            ? isset($topIds[(string) $record['id']])
            : 'RUB' === $record['currency'] && bccomp((string) $record['amount'], $threshold, 2) >= 0;
        if ($isMaterial) {
            $reasons[] = Reason::MATERIAL;
        }
        if (!$uncategorized && null !== $record['ai_category_id'] && $record['ai_category_id'] !== $categoryId) {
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
     * Порога нет — существенны 10 крупнейших операций RUB периода.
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
