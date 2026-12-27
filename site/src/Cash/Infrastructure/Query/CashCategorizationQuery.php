<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Application\DTO\CashAiAutoApplyGateStats;
use App\Cash\Application\DTO\CashAiRuleProposal;
use App\Cash\Application\DTO\CashCategorizationCategory;
use App\Cash\Application\DTO\CashCategorizationExample;
use App\Cash\Application\DTO\CashCategorizationHistoryCase;
use App\Cash\Application\DTO\CashCategorizationHistoryItem;
use App\Cash\Application\DTO\CashCategorizationOperation;
use App\Cash\Application\DTO\CashCategorizationStats;
use App\Cash\Application\DTO\CashCategorySuggestionView;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Entity\Transaction\CashTransaction;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Enum\Transaction\CashTransactionAutoRuleConditionField;
use App\Cash\Enum\Transaction\CashTransactionSplitSource;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

/**
 * Данные для ИИ-подсказок статей ДДС (docs/tasks/ai/stages/stage-2.md).
 *
 * «Без статьи» — статьи нет или это системная «Нераспределённое» (`CF_UNALLOC`,
 * легаси `UNALLOCATED`), не больше одной строки разбивки (мультиразбивку сделал человек),
 * не перевод, не удалена, дата не в закрытом периоде компании.
 */
final readonly class CashCategorizationQuery
{
    /** Операция с таким числом сбоев ответа больше не запрашивается: не платить за безнадёжные. Истечение без ответа (`expired`) — сбой доставки, не считается. */
    public const MAX_FAILED_ATTEMPTS = 3;

    /** Операция `tx` ждёт статью; нужны `company`, `category` и параметры :companyId, :unallocatedCodes. */
    public const UNCATEGORIZED = <<<'SQL'
        tx.company_id = :companyId
        AND tx.deleted_at IS NULL
        AND tx.is_transfer = false
        AND (tx.cashflow_category_id IS NULL OR category.system_code IN (:unallocatedCodes))
        AND (SELECT count(*) FROM cash_transaction_split split WHERE split.cash_transaction_id = tx.id) <= 1
        AND (company.finance_lock_before IS NULL OR tx.occurred_at >= company.finance_lock_before)
        SQL;

    /**
     * Перевод собственных средств (docs/tasks/ai-routines/measurements/stage-1.md): между своими счетами,
     * в «налоговую копилку». Статьи ДДС у него нет, модель по нему не отвечает — не отправлять и не платить.
     * Депозиты и кредиты с той же фразой — настоящие статьи, они не переводы.
     */
    private const TRANSFER_PATTERN = '(перевод\s+собственных\s+средств|перемещение\s+собственных\s+средств|внутреннее\s+перемещение)';
    private const TRANSFER_EXCLUDE_PATTERN = '(депозит|кредит|займ|процент)';

    /**
     * Фраза перевода — признак, пока компания сама не разнесла в статьи хотя бы 3 такие операции: иначе
     * (у одного кабинета «перевод собственных средств» — погашение кредита) решает её история. Одна случайная
     * разнесённая операция правило не выключает: у COMPSHOP одна из 106 стояла в «Транспортных расходах».
     * COALESCE: у пустого назначения условие иначе NULL, и `NOT (...)` выбросило бы операцию из кандидатов.
     */
    private const TRANSFER_LIKE = <<<'SQL'
        (COALESCE(tx.description, '') ~* :transferPattern AND COALESCE(tx.description, '') !~* :transferExclude
         AND (SELECT count(*) FROM (
             SELECT 1 FROM cash_transaction own
             JOIN "cashflow_categories" own_category ON own_category.id = own.cashflow_category_id
             WHERE own.company_id = :companyId AND own.deleted_at IS NULL AND own_category.is_system = false
               AND own.description ~* :transferPattern AND own.description !~* :transferExclude
             LIMIT 3
         ) own_decisions) < 3)
        SQL;

    /**
     * Статью операции `tx` поставил человек: ручная разбивка (правка, принятая подсказка ИИ, исправление после ИИ
     * или автоправила) либо вердикт проверки статей с той же статьёй. Источник разбивки меняется только вместе со
     * статьёй (`CashTransaction::replaceSplits`): правка суммы или описания ручной её не делает. Нужен :companyId.
     */
    private const HUMAN_DECISION = <<<'SQL'
        (EXISTS (SELECT 1 FROM cash_transaction_split human
                 WHERE human.cash_transaction_id = tx.id AND human.source = 'manual') OR
        SQL
        .' '.CashCategoryReviewQuery::CURRENT_VERDICT.')';

    /** Порог предложения автоправила по ИИ-подсказкам: операций со статьёй человека. */
    public const RULE_PROPOSAL_MIN_CONFIRMED = 3;

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Операции без статьи, которым подсказку ещё не запрашивали (или прошлые попытки сорвались).
     * «Нет ответа» на прошлой версии промпта — повод спросить ещё раз, ровно один: ответ на текущей
     * (`$promptVersion`, `task_type/vN` из результата сервиса) операцию больше не возвращает.
     *
     * @return list<CashCategorizationOperation>
     */
    public function findCandidates(string $companyId, \DateTimeImmutable $occurredFrom, \DateTimeImmutable $createdBefore, int $limit, string $promptVersion): array
    {
        Assert::uuid($companyId);
        Assert::range($limit, 1, 1000);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT tx.id, tx.direction, tx.amount, tx.currency, tx.occurred_at, tx.description,
                    COALESCE(counterparty.display_name, counterparty.name) AS counterparty
             FROM cash_transaction tx
             JOIN "companies" company ON company.id = tx.company_id
             LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
             LEFT JOIN counterparty ON counterparty.id = tx.counterparty_id AND counterparty.company_id = :companyId
             WHERE '.self::UNCATEGORIZED.'
               AND tx.occurred_at >= :occurredFrom
               AND tx.created_at < :createdBefore
               AND NOT '.self::TRANSFER_LIKE.'
               AND NOT EXISTS (
                   SELECT 1 FROM cash_category_suggestion s
                   WHERE s.company_id = :companyId AND s.transaction_id = tx.id
                     AND (s.status NOT IN (\'failed\', \'stale\', \'no_answer\')
                          OR (s.status = \'no_answer\' AND s.prompt_version IS NOT DISTINCT FROM :promptVersion))
               )
               AND (
                   SELECT count(*) FROM cash_category_suggestion s
                   WHERE s.company_id = :companyId AND s.transaction_id = tx.id AND s.status = \'failed\' AND s.error_code IS DISTINCT FROM \'expired\'
               ) < :maxFailed
             ORDER BY tx.occurred_at DESC, tx.id
             LIMIT :limit',
            [
                'companyId' => $companyId,
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
                'occurredFrom' => $occurredFrom->format('Y-m-d'),
                'createdBefore' => $createdBefore->format('Y-m-d H:i:s'),
                'maxFailed' => self::MAX_FAILED_ATTEMPTS,
                'limit' => $limit,
                'transferPattern' => self::TRANSFER_PATTERN,
                'transferExclude' => self::TRANSFER_EXCLUDE_PATTERN,
                'promptVersion' => $promptVersion,
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING],
        );

        return array_map(self::operation(...), $rows);
    }

    /**
     * Операции месяца для ИИ-перепроверки статьи: с несистемной статьёй и одной разбивкой, не подтверждённые человеком
     * в проверке, без ответа ИИ о текущей статье и без запроса новее `$waitingSince`. Крупные раньше.
     *
     * @return list<CashCategorizationHistoryCase>
     */
    public function findAiCheckCandidates(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $before, \DateTimeImmutable $waitingSince, int $limit): array
    {
        Assert::uuid($companyId);
        Assert::range($limit, 1, 1000);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT tx.id, tx.direction, tx.amount, tx.currency, tx.occurred_at, tx.description,
                    COALESCE(counterparty.display_name, counterparty.name) AS counterparty,
                    tx.cashflow_category_id AS category_id
             FROM cash_transaction tx
             JOIN "companies" company ON company.id = tx.company_id
             JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id AND category.company_id = :companyId
             LEFT JOIN counterparty ON counterparty.id = tx.counterparty_id AND counterparty.company_id = :companyId
             WHERE tx.company_id = :companyId
               AND tx.occurred_at >= :from AND tx.occurred_at < :before
               AND tx.deleted_at IS NULL
               AND tx.is_transfer = false
               AND category.is_system = false
               AND (company.finance_lock_before IS NULL OR tx.occurred_at >= company.finance_lock_before)
               AND (SELECT count(*) FROM cash_transaction_split split WHERE split.cash_transaction_id = tx.id) = 1
               AND NOT EXISTS (
                   SELECT 1 FROM cash_category_review_item reviewed
                   WHERE reviewed.company_id = :companyId AND reviewed.transaction_id = tx.id
                     AND reviewed.category_after_id = tx.cashflow_category_id
               )
               AND NOT EXISTS (
                   SELECT 1 FROM cash_category_ai_check ai_check
                   WHERE ai_check.company_id = :companyId AND ai_check.transaction_id = tx.id
                     AND ((ai_check.answered_at IS NULL AND ai_check.requested_at > :waitingSince)
                          OR (ai_check.answered_at IS NOT NULL AND ai_check.checked_category_id = tx.cashflow_category_id))
               )
             ORDER BY tx.amount DESC, tx.id
             LIMIT :limit',
            [
                'companyId' => $companyId,
                'from' => $from->format('Y-m-d'),
                'before' => $before->format('Y-m-d'),
                'waitingSince' => $waitingSince->format('Y-m-d H:i:s'),
                'limit' => $limit,
            ],
        );

        return array_map(static fn (array $row): CashCategorizationHistoryCase => new CashCategorizationHistoryCase(
            self::operation($row),
            (string) $row['category_id'],
        ), $rows);
    }

    /**
     * Примеры для пачки (docs/tasks/ai-routines, этап 3; docs/tasks/cash-categorization-memory): решения компании
     * за год, похожие на операции пачки. Решение компании — операция с одной разбивкой и несистемной статьёй,
     * кроме статьи от автоприменения ИИ, которую человек не подтвердил: модель не учится на своих ответах.
     * Принятая подсказка — решение человека. Для каждой операции пачки — до `$perOperation` примеров: сначала тот
     * же контрагент (решения человека раньше разнесённых автоправилом: правило не узнало операцию пачки, значит,
     * она на них не похожа), затем больше общих слов назначения (полнотекстовый поиск, русская морфология).
     * Один запрос.
     *
     * @param list<string> $transactionIds операции пачки
     * @param list<string> $excludeIds операции, чьи статьи модели не показывать (перепроверка вслепую)
     *
     * @return list<CashCategorizationExample>
     */
    public function findExamplesFor(string $companyId, array $transactionIds, \DateTimeImmutable $occurredFrom, int $perOperation, int $limit, array $excludeIds = []): array
    {
        Assert::uuid($companyId);
        Assert::allUuid($transactionIds);
        Assert::range($perOperation, 1, 10);
        Assert::range($limit, 1, 50);
        if ([] === $transactionIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'WITH batch AS MATERIALIZED (
                 -- Слова назначения через «или»: пример похож, если делит с операцией хоть одно слово, ранг — по числу общих.
                 SELECT b.counterparty_id, b.direction,
                        CASE WHEN b.description ~ \'[[:alpha:]]{2}\'
                             THEN NULLIF(replace(plainto_tsquery(\'russian\', b.description)::text, \'&\', \'|\'), \'\')::tsquery
                        END AS words
                 FROM cash_transaction b
                 WHERE b.company_id = :companyId AND b.id IN (:ids)
             ), pool AS MATERIALIZED (
                 SELECT tx.id, tx.direction, tx.description, tx.counterparty_id, tx.occurred_at,
                        COALESCE(counterparty.display_name, counterparty.name) AS counterparty,
                        tx.cashflow_category_id AS category_id,
                        to_tsvector(\'russian\', COALESCE(tx.description, \'\')) AS document,
                        '.self::HUMAN_DECISION.' AS human
                 FROM cash_transaction tx
                 JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id AND category.company_id = :companyId
                 LEFT JOIN counterparty ON counterparty.id = tx.counterparty_id AND counterparty.company_id = :companyId
                 WHERE tx.company_id = :companyId
                   AND tx.id NOT IN (:excludeIds)
                   AND tx.deleted_at IS NULL
                   AND tx.is_transfer = false
                   AND tx.occurred_at >= :occurredFrom
                   AND category.is_system = false
                   AND (SELECT count(*) FROM cash_transaction_split split WHERE split.cash_transaction_id = tx.id) = 1
                   AND (NOT EXISTS (
                            SELECT 1 FROM cash_category_suggestion s
                            WHERE s.company_id = :companyId AND s.transaction_id = tx.id
                              AND s.status = \'auto_applied\' AND s.category_id = tx.cashflow_category_id
                        ) OR '.self::HUMAN_DECISION.')
             )
             SELECT picked.direction, picked.description, picked.counterparty, picked.category_id
             FROM (
                 SELECT DISTINCT ON (near.id) near.id, near.direction, near.description, near.counterparty,
                        near.category_id, near.same_counterparty, near.human_first, near.rank
                 FROM batch
                 CROSS JOIN LATERAL (
                     SELECT pool.*,
                            COALESCE(pool.counterparty_id = batch.counterparty_id, false) AS same_counterparty,
                            (COALESCE(pool.counterparty_id = batch.counterparty_id, false) AND pool.human) AS human_first,
                            CASE WHEN batch.words IS NULL THEN 0 ELSE ts_rank(pool.document, batch.words) END AS rank
                     FROM pool
                     -- Направление — как у операции: пример поступления списанию не подсказка (и в промпте, и в evals).
                     WHERE pool.direction = batch.direction
                       AND (pool.counterparty_id = batch.counterparty_id
                            OR (batch.words IS NOT NULL AND pool.document @@ batch.words))
                     ORDER BY same_counterparty DESC, human_first DESC, rank DESC, pool.occurred_at DESC, pool.id
                     LIMIT :perOperation
                 ) near
                 ORDER BY near.id, near.same_counterparty DESC, near.human_first DESC, near.rank DESC
             ) picked
             ORDER BY picked.same_counterparty DESC, picked.human_first DESC, picked.rank DESC, picked.id
             LIMIT :limit',
            [
                'companyId' => $companyId,
                'cashTransactionClass' => CashTransaction::class,
                'ids' => $transactionIds,
                'excludeIds' => [...$excludeIds, ...$transactionIds],
                'occurredFrom' => $occurredFrom->format('Y-m-d'),
                'perOperation' => $perOperation,
                'limit' => $limit,
            ],
            ['ids' => ArrayParameterType::STRING, 'excludeIds' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): CashCategorizationExample => new CashCategorizationExample(
            direction: (string) $row['direction'],
            description: null === $row['description'] ? null : (string) $row['description'],
            counterparty: null === $row['counterparty'] ? null : (string) $row['counterparty'],
            categoryId: (string) $row['category_id'],
        ), $rows);
    }

    /**
     * История контрагента для операций пачки (`history` в categorize_payload, docs/tasks/cash-categorization-memory):
     * в какие статьи люди компании относили того же контрагента в том же направлении за год — до `$perOperation`
     * статей по убыванию числа решений, при равенстве свежее раньше. Считаются только решения человека
     * (`HUMAN_DECISION`): операции, разнесённые автоправилом, правило пачке не подошло, и они сбивают —
     * на проде однозначная история из ручных решений верна в 94 % случаев против 80 % из всех.
     *
     * Один запрос; история считается один раз на пару «контрагент, направление», а не на операцию: пачка из
     * 50 операций одного контрагента не читает его операции 50 раз. Операции пачки и `$excludeIds`
     * в историю не входят.
     *
     * @param list<string> $transactionIds операции пачки
     * @param list<string> $categoryIds статьи справочника пачки: места в истории делят только они — частая, но
     *                                  ушедшая из справочника статья (архив, стала группой) не вытесняет остальные
     * @param list<string> $excludeIds операции, чьи статьи модели не показывать (перепроверка вслепую)
     *
     * @return array<string, list<CashCategorizationHistoryItem>> по id операции
     */
    public function findCounterpartyHistoryFor(string $companyId, array $transactionIds, array $categoryIds, \DateTimeImmutable $occurredFrom, int $perOperation, array $excludeIds = []): array
    {
        Assert::uuid($companyId);
        Assert::allUuid($transactionIds);
        Assert::allUuid($categoryIds);
        Assert::range($perOperation, 1, 3);
        if ([] === $transactionIds || [] === $categoryIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'WITH batch AS MATERIALIZED (
                 SELECT b.id, b.counterparty_id, b.direction
                 FROM cash_transaction b
                 WHERE b.company_id = :companyId AND b.id IN (:ids) AND b.counterparty_id IS NOT NULL
             ), counted AS (
                 SELECT pair.counterparty_id, pair.direction, tx.cashflow_category_id AS category_id,
                        count(*) AS decisions, max(tx.occurred_at) AS last_date
                 FROM (SELECT DISTINCT batch.counterparty_id, batch.direction FROM batch) pair
                 JOIN cash_transaction tx ON tx.company_id = :companyId AND tx.counterparty_id = pair.counterparty_id
                      AND tx.direction = pair.direction
                 JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id AND category.company_id = :companyId
                 WHERE tx.deleted_at IS NULL
                   AND tx.id NOT IN (:excludeIds)
                   AND tx.cashflow_category_id IN (:categoryIds)
                   AND tx.is_transfer = false
                   AND tx.occurred_at >= :occurredFrom
                   AND category.is_system = false
                   AND (SELECT count(*) FROM cash_transaction_split split WHERE split.cash_transaction_id = tx.id) = 1
                   AND '.self::HUMAN_DECISION.'
                 GROUP BY pair.counterparty_id, pair.direction, tx.cashflow_category_id
             )
             SELECT batch.id AS operation_id, ranked.category_id, ranked.decisions, ranked.last_date
             FROM batch
             JOIN (
                 SELECT counted.counterparty_id, counted.direction, counted.category_id, counted.decisions, counted.last_date,
                        row_number() OVER (
                            PARTITION BY counted.counterparty_id, counted.direction
                            ORDER BY counted.decisions DESC, counted.last_date DESC, counted.category_id
                        ) AS position
                 FROM counted
             ) ranked ON ranked.counterparty_id = batch.counterparty_id AND ranked.direction = batch.direction
             WHERE ranked.position <= :perOperation
             ORDER BY batch.id, ranked.position',
            [
                'companyId' => $companyId,
                'cashTransactionClass' => CashTransaction::class,
                'ids' => $transactionIds,
                'excludeIds' => [...$excludeIds, ...$transactionIds],
                'categoryIds' => $categoryIds,
                'occurredFrom' => $occurredFrom->format('Y-m-d'),
                'perOperation' => $perOperation,
            ],
            ['ids' => ArrayParameterType::STRING, 'excludeIds' => ArrayParameterType::STRING, 'categoryIds' => ArrayParameterType::STRING],
        );

        $history = [];
        foreach ($rows as $row) {
            $history[(string) $row['operation_id']][] = new CashCategorizationHistoryItem(
                (string) $row['category_id'],
                (int) $row['decisions'],
                new \DateTimeImmutable((string) $row['last_date']),
            );
        }

        return $history;
    }

    /**
     * История ручных категоризаций для золотого набора evals (docs/tasks/ai/stages/stage-2.md, 2.2):
     * операции с одной ручной разбивкой и несистемной статьёй, не переводы, не удалённые, без
     * принятой ИИ-подсказки (набор не учится на ответах модели). Не больше `$perCategory`
     * последних операций на статью — частые статьи не заслоняют редкие.
     *
     * @return list<CashCategorizationHistoryCase>
     */
    public function findManuallyCategorized(string $companyId, int $perCategory, int $limit): array
    {
        Assert::uuid($companyId);
        Assert::range($perCategory, 1, 1000);
        Assert::range($limit, 1, 10000);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT ranked.id, ranked.direction, ranked.amount, ranked.currency, ranked.occurred_at,
                    ranked.description, ranked.counterparty, ranked.category_id
             FROM (
                 SELECT tx.id, tx.direction, tx.amount, tx.currency, tx.occurred_at, tx.description,
                        COALESCE(counterparty.display_name, counterparty.name) AS counterparty,
                        tx.cashflow_category_id AS category_id,
                        row_number() OVER (PARTITION BY tx.cashflow_category_id ORDER BY tx.occurred_at DESC, tx.id) AS rank
                 FROM cash_transaction tx
                 JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id AND category.company_id = :companyId
                 JOIN cash_transaction_split split ON split.cash_transaction_id = tx.id AND split.source = :manual
                 LEFT JOIN counterparty ON counterparty.id = tx.counterparty_id AND counterparty.company_id = :companyId
                 WHERE tx.company_id = :companyId
                   AND tx.deleted_at IS NULL
                   AND tx.is_transfer = false
                   AND category.is_system = false
                   AND (SELECT count(*) FROM cash_transaction_split other WHERE other.cash_transaction_id = tx.id) = 1
                   AND NOT EXISTS (
                       SELECT 1 FROM cash_category_suggestion s
                       WHERE s.company_id = :companyId AND s.transaction_id = tx.id AND s.status = \'accepted\'
                   )
             ) ranked
             WHERE ranked.rank <= :perCategory
             ORDER BY ranked.occurred_at DESC, ranked.id
             LIMIT :limit',
            [
                'companyId' => $companyId,
                'manual' => CashTransactionSplitSource::MANUAL->value,
                'perCategory' => $perCategory,
                'limit' => $limit,
            ],
        );

        return array_map(static fn (array $row): CashCategorizationHistoryCase => new CashCategorizationHistoryCase(
            self::operation($row),
            (string) $row['category_id'],
        ), $rows);
    }

    /**
     * Решения людей по подсказкам с уверенностью не ниже `$minConfidence` — ворота автоприменения.
     * Решение правкой операции — подсказка висела, а операция получила статью; исправленное
     * автоприменение — статья операции больше не та, что применил ИИ (удалённые не считаются).
     * Правка считается решением человека только при ручной разбивке (`manual`): статья от
     * автоправила или импорта качество подсказок не подтверждает и не опровергает.
     */
    public function autoApplyGateStats(string $companyId, float $minConfidence): CashAiAutoApplyGateStats
    {
        Assert::uuid($companyId);

        $row = $this->connection->fetchAssociative(
            'SELECT
                 count(*) FILTER (WHERE d.status = \'accepted\' OR (d.status = \'suggested\' AND d.edited AND d.tx_category = d.category_id)) AS right_count,
                 count(*) FILTER (WHERE d.status = \'dismissed\' OR (d.status = \'suggested\' AND d.edited AND d.tx_category <> d.category_id)) AS wrong_count,
                 count(*) FILTER (WHERE d.status = \'auto_applied\') AS auto_applied,
                 count(*) FILTER (WHERE d.status = \'auto_applied\' AND d.edited AND d.tx_category <> d.category_id) AS auto_corrected
             FROM (
                 SELECT s.status, s.category_id, tx.cashflow_category_id AS tx_category,
                        (tx.cashflow_category_id IS NOT NULL
                         AND category.system_code IS DISTINCT FROM :unallocated
                         AND category.system_code IS DISTINCT FROM :legacyUnallocated
                         AND EXISTS (
                             SELECT 1 FROM cash_transaction_split split
                             WHERE split.cash_transaction_id = tx.id AND split.source = :manual
                         )) AS edited
                 FROM cash_category_suggestion s
                 JOIN cash_transaction tx ON tx.id = s.transaction_id AND tx.company_id = :companyId
                 LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
                 WHERE s.company_id = :companyId AND s.confidence >= :minConfidence AND tx.deleted_at IS NULL
             ) d',
            [
                'companyId' => $companyId,
                'minConfidence' => $minConfidence,
                'unallocated' => CashflowCategory::CODE_UNALLOCATED,
                'legacyUnallocated' => CashflowCategory::SYSTEM_UNALLOCATED,
                'manual' => CashTransactionSplitSource::MANUAL->value,
            ],
        );
        $autoCorrected = (int) ($row['auto_corrected'] ?? 0);

        return new CashAiAutoApplyGateStats(
            right: (int) ($row['right_count'] ?? 0),
            // Исправленное автоприменение — ошибка, которую человек увидел и поправил.
            wrong: (int) ($row['wrong_count'] ?? 0) + $autoCorrected,
            autoApplied: (int) ($row['auto_applied'] ?? 0),
            autoCorrected: $autoCorrected,
        );
    }

    /**
     * Предложения автоправил «контрагент + направление → статья» по операциям с ИИ-подсказкой.
     *
     * Подтверждение текущей статьи доказывают аудит ручного решения или действующий вердикт.
     * Группы строятся по самостоятельным операциям и активным несистемным листовым статьям.
     * Подтверждение — статья человека совпала с подсказкой; против — подсказка отклонена или
     * человек выбрал другую статью. Предложение — не меньше `$minConfirmed` подтверждённых
     * операций, все с одной статьёй, и ни одного решения против в группе. Контрагент в
     * архиве или уже с активным правилом по контрагенту — не предлагается.
     *
     * @return list<CashAiRuleProposal>
     */
    public function findRuleProposals(string $companyId, int $minConfirmed = self::RULE_PROPOSAL_MIN_CONFIRMED, int $limit = 50, int $offset = 0): array
    {
        Assert::uuid($companyId);
        Assert::range($minConfirmed, 1, 1000);
        Assert::range($limit, 1, 500);

        Assert::greaterThanEq($offset, 0);

        $rows = $this->connection->fetchAllAssociative(
            'WITH d AS (
                 SELECT s.transaction_id, s.status, s.category_id, tx.counterparty_id, tx.direction, tx.occurred_at,
                        CASE WHEN s.status IN (\'accepted\', \'suggested\', \'auto_applied\')
                              AND tx.cashflow_category_id IS NOT NULL
                              AND category.system_code IS DISTINCT FROM :unallocated
                              AND category.system_code IS DISTINCT FROM :legacyUnallocated
                              AND '.CashTransactionAutoRuleCandidateQuery::HUMAN_CATEGORY_DECISION.'
                             THEN tx.cashflow_category_id END AS human_category,
                        (s.status = \'suggested\' AND '.self::UNCATEGORIZED.') AS pending
                 FROM cash_category_suggestion s
                 JOIN cash_transaction tx ON tx.id = s.transaction_id AND tx.company_id = :companyId
                 JOIN "companies" company ON company.id = tx.company_id
                 '.CashTransactionAutoRuleCandidateQuery::HUMAN_CATEGORY_JOINS.'
                 LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
                 WHERE s.company_id = :companyId AND tx.deleted_at IS NULL AND tx.counterparty_id IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM cash_transfer tr WHERE tr.company_id = :companyId
                       AND tx.id IN (tr.source_transaction_id, tr.target_transaction_id))
             ), v AS (
                 SELECT d.*,
                        (d.human_category = d.category_id) AS confirmed,
                        (d.status = \'dismissed\' OR d.human_category <> d.category_id) AS against
                 FROM d
             ), g AS (
                 SELECT v.counterparty_id, v.direction,
                        min(v.category_id::text) FILTER (WHERE v.confirmed)::uuid AS category_id,
                        count(DISTINCT v.transaction_id) FILTER (WHERE v.confirmed) AS confirmed,
                        (array_agg(v.transaction_id ORDER BY v.occurred_at DESC, v.transaction_id DESC)
                            FILTER (WHERE v.confirmed))[1] AS sample_transaction_id
                 FROM v
                 GROUP BY v.counterparty_id, v.direction
                 HAVING count(DISTINCT v.transaction_id) FILTER (WHERE v.confirmed) >= :minConfirmed
                    AND count(DISTINCT v.category_id) FILTER (WHERE v.confirmed) = 1
                    AND NOT coalesce(bool_or(v.against), false)
             )
             SELECT g.counterparty_id, counterparty.name AS counterparty_name, g.direction, g.category_id,
                    category.name AS category_name, g.confirmed, g.sample_transaction_id,
                    (SELECT count(DISTINCT p.transaction_id) FROM d p
                     WHERE p.counterparty_id = g.counterparty_id AND p.direction = g.direction
                       AND p.pending AND p.category_id = g.category_id) AS pending
             FROM g
             JOIN "counterparty" counterparty ON counterparty.id = g.counterparty_id
                  AND counterparty.company_id = :companyId AND counterparty.is_archived = false
             JOIN "cashflow_categories" category ON category.id = g.category_id
                  AND category.company_id = :companyId AND category.status = :active
                  AND NOT category.is_system AND NOT EXISTS (
                     SELECT 1 FROM cashflow_categories child WHERE child.company_id = :companyId AND child.parent_id = category.id
                  )
             WHERE NOT EXISTS (
                       SELECT 1
                       FROM cash_transaction_auto_rule rule
                       JOIN cash_transaction_auto_rule_condition condition ON condition.auto_rule_id = rule.id
                       WHERE rule.company_id = :companyId AND rule.is_active
                         AND condition.field = :counterpartyField AND condition.counterparty_id = g.counterparty_id
                   )
             ORDER BY g.confirmed DESC, counterparty.name, g.direction, g.counterparty_id
             LIMIT :limit OFFSET :offset',
            [
                'companyId' => $companyId,
                'cashTransactionClass' => CashTransaction::class,
                'unallocated' => CashflowCategory::CODE_UNALLOCATED,
                'legacyUnallocated' => CashflowCategory::SYSTEM_UNALLOCATED,
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
                'active' => CashflowCategoryStatus::ACTIVE->value,
                'counterpartyField' => CashTransactionAutoRuleConditionField::COUNTERPARTY->value,
                'minConfirmed' => $minConfirmed,
                'limit' => $limit, 'offset' => $offset,
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): CashAiRuleProposal => new CashAiRuleProposal(
            counterpartyId: (string) $row['counterparty_id'],
            counterpartyName: (string) $row['counterparty_name'],
            direction: CashDirection::from((string) $row['direction']),
            categoryId: (string) $row['category_id'],
            categoryName: (string) $row['category_name'],
            confirmed: (int) $row['confirmed'],
            pending: (int) $row['pending'],
            sampleTransactionId: (string) $row['sample_transaction_id'],
        ), $rows);
    }

    /**
     * Подсказки, которые можно применить без человека: показаны, уверенность не ниже порога,
     * вердикт сервиса `accepted`, операция всё ещё без статьи, и человек не отменял её назначение.
     *
     * @return list<string> id подсказок
     */
    public function findAutoApplicable(string $companyId, float $minConfidence, int $limit): array
    {
        Assert::uuid($companyId);
        Assert::range($limit, 1, 1000);

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT s.id
             FROM cash_category_suggestion s
             JOIN cash_transaction tx ON tx.id = s.transaction_id
             JOIN "companies" company ON company.id = tx.company_id
             LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
             WHERE s.company_id = :companyId AND s.status = \'suggested\' AND s.verdict = \'accepted\'
               AND s.confidence >= :minConfidence
               AND '.self::UNCATEGORIZED.'
               AND NOT EXISTS (
                   SELECT 1 FROM cash_assignment_batch_item item
                   JOIN cash_assignment_batch batch ON batch.company_id = item.company_id AND batch.id = item.batch_id
                   WHERE item.company_id = s.company_id AND item.transaction_id = s.transaction_id
                     AND item.after_fingerprint IS NOT NULL AND batch.undone_at IS NOT NULL
               )
             ORDER BY s.requested_at, s.id
             LIMIT :limit',
            [
                'companyId' => $companyId,
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
                'minConfidence' => $minConfidence,
                'limit' => $limit,
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING],
        ));
    }

    /**
     * Автоприменённые статьи, которые всё ещё стоят на операции: значок «ИИ» в списке.
     *
     * @param list<string> $transactionIds
     *
     * @return array<string, int> id операции → уверенность, %
     */
    public function autoAppliedConfidence(string $companyId, array $transactionIds): array
    {
        Assert::uuid($companyId);
        Assert::allUuid($transactionIds);
        if ([] === $transactionIds) {
            return [];
        }

        $rows = $this->connection->fetchAllKeyValue(
            'SELECT s.transaction_id, s.confidence
             FROM cash_category_suggestion s
             JOIN cash_transaction tx ON tx.id = s.transaction_id AND tx.company_id = :companyId
             WHERE s.company_id = :companyId AND s.status = \'auto_applied\' AND s.transaction_id IN (:ids)
               AND tx.cashflow_category_id = s.category_id',
            ['companyId' => $companyId, 'ids' => $transactionIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(static fn (mixed $confidence): int => (int) round(100 * (float) $confidence), $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function operation(array $row): CashCategorizationOperation
    {
        return new CashCategorizationOperation(
            id: (string) $row['id'],
            direction: (string) $row['direction'],
            amount: (string) $row['amount'],
            currency: (string) $row['currency'],
            occurredAt: new \DateTimeImmutable((string) $row['occurred_at']),
            description: null === $row['description'] ? null : (string) $row['description'],
            counterparty: null === $row['counterparty'] ? null : (string) $row['counterparty'],
        );
    }

    /**
     * Конечные активные несистемные статьи компании с путём от корня.
     *
     * @return list<CashCategorizationCategory>
     */
    public function findLeafCategories(string $companyId): array
    {
        Assert::uuid($companyId);

        $rows = $this->connection->fetchAllAssociative(
            'WITH RECURSIVE tree AS (
                 SELECT c.id, c.parent_id, c.name::text AS path, c.status, c.is_system, c.operation_type, c.description
                 FROM "cashflow_categories" c
                 WHERE c.company_id = :companyId AND c.parent_id IS NULL
                 UNION ALL
                 SELECT c.id, c.parent_id, tree.path || \' / \' || c.name, c.status, c.is_system, c.operation_type, c.description
                 FROM "cashflow_categories" c
                 JOIN tree ON tree.id = c.parent_id
                 WHERE c.company_id = :companyId
             )
             SELECT tree.id, tree.path, tree.operation_type, tree.description
             FROM tree
             WHERE tree.status = \'active\'
               AND tree.is_system = false
               AND NOT EXISTS (SELECT 1 FROM "cashflow_categories" child WHERE child.parent_id = tree.id)
             ORDER BY tree.path',
            ['companyId' => $companyId],
        );

        return array_map(static fn (array $row): CashCategorizationCategory => new CashCategorizationCategory(
            id: (string) $row['id'],
            path: (string) $row['path'],
            operationType: null === $row['operation_type'] ? null : (string) $row['operation_type'],
            description: null === $row['description'] ? null : (string) $row['description'],
        ), $rows);
    }

    /**
     * Какие из операций всё ещё без статьи: подсказка к остальным устарела.
     *
     * @param list<string> $transactionIds
     *
     * @return array<string, true>
     */
    public function uncategorizedAmong(string $companyId, array $transactionIds): array
    {
        Assert::uuid($companyId);
        Assert::allUuid($transactionIds);
        if ([] === $transactionIds) {
            return [];
        }

        $ids = $this->connection->fetchFirstColumn(
            'SELECT tx.id
             FROM cash_transaction tx
             JOIN "companies" company ON company.id = tx.company_id
             LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
             WHERE '.self::UNCATEGORIZED.' AND tx.id IN (:ids)',
            [
                'companyId' => $companyId,
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
                'ids' => $transactionIds,
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::STRING],
        );

        return array_fill_keys(array_map('strval', $ids), true);
    }

    /**
     * Операции, по которым ответ ИИ ещё не пришёл.
     *
     * @return array<string, true>
     */
    public function requestedTransactions(string $companyId): array
    {
        Assert::uuid($companyId);
        $ids = $this->connection->fetchFirstColumn("SELECT DISTINCT transaction_id FROM cash_category_suggestion WHERE company_id = ? AND status = 'requested'", [$companyId]);

        return array_fill_keys(array_map('strval', $ids), true);
    }

    /**
     * Показываемые подсказки для операций страницы списка: одна выборка на страницу.
     * Операция, уже получившая статью, подсказку не показывает.
     *
     * @param list<string>|null $transactionIds null — вся очередь компании
     *
     * @return array<string, CashCategorySuggestionView> transactionId → подсказка
     */
    public function shownSuggestions(string $companyId, ?array $transactionIds): array
    {
        Assert::uuid($companyId);
        Assert::allUuid($transactionIds ?? []);
        if ([] === $transactionIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.id, s.transaction_id, s.confidence, s.verdict, s.category_id, suggested.name AS category_name
             FROM cash_category_suggestion s
             JOIN cash_transaction tx ON tx.id = s.transaction_id
             JOIN "companies" company ON company.id = tx.company_id
             LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
             JOIN "cashflow_categories" suggested ON suggested.id = s.category_id AND suggested.company_id = :companyId
             WHERE s.company_id = :companyId AND s.status = \'suggested\''.(null === $transactionIds ? '' : ' AND s.transaction_id IN (:ids)').'
               AND '.self::UNCATEGORIZED,
            [
                'companyId' => $companyId,
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
            ] + (null === $transactionIds ? [] : ['ids' => $transactionIds]),
            ['unallocatedCodes' => ArrayParameterType::STRING, 'ids' => ArrayParameterType::STRING],
        );

        $views = [];
        foreach ($rows as $row) {
            $views[(string) $row['transaction_id']] = new CashCategorySuggestionView(
                id: (string) $row['id'],
                categoryId: (string) $row['category_id'],
                categoryName: (string) $row['category_name'],
                confidencePercent: (int) round(100 * (float) $row['confidence']),
                needsReview: 'accepted' !== $row['verdict'],
            );
        }

        return $views;
    }

    /**
     * @param \DateTimeImmutable|null $requestedSince только подсказки, запрошенные с этого момента
     * @param \DateTimeImmutable|null $occurredFrom окно операций для счётчика переводов (null — не считать)
     */
    public function stats(string $companyId, ?\DateTimeImmutable $requestedSince = null, ?\DateTimeImmutable $occurredFrom = null): CashCategorizationStats
    {
        Assert::uuid($companyId);
        // Нижняя граница по умолчанию — «всё время»: один текст запроса на оба случая.
        $since = ($requestedSince ?? new \DateTimeImmutable('1970-01-01'))->format('Y-m-d H:i:s');

        /** @var array<string, int|string> $byStatus */
        $byStatus = $this->connection->fetchAllKeyValue(
            'SELECT status, count(*) FROM cash_category_suggestion WHERE company_id = :companyId AND requested_at >= :since GROUP BY status',
            ['companyId' => $companyId, 'since' => $since],
        );
        // Висящая подсказка у операции, которая уже со статьёй: человек решил правкой операции.
        $edited = $this->connection->fetchAssociative(
            'SELECT count(*) FILTER (WHERE tx.cashflow_category_id IS DISTINCT FROM s.category_id) AS corrected,
                    count(*) FILTER (WHERE tx.cashflow_category_id = s.category_id) AS confirmed
             FROM cash_category_suggestion s
             JOIN cash_transaction tx ON tx.id = s.transaction_id AND tx.company_id = :companyId
             LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
             WHERE s.company_id = :companyId AND s.status = \'suggested\' AND s.requested_at >= :since
               AND tx.deleted_at IS NULL
               AND tx.cashflow_category_id IS NOT NULL
               AND category.system_code IS DISTINCT FROM :unallocated
               AND category.system_code IS DISTINCT FROM :legacyUnallocated',
            [
                'companyId' => $companyId,
                'since' => $since,
                'unallocated' => CashflowCategory::CODE_UNALLOCATED,
                'legacyUnallocated' => CashflowCategory::SYSTEM_UNALLOCATED,
            ],
        );

        $transferLike = null === $occurredFrom ? 0 : (int) $this->connection->fetchOne(
            'SELECT count(*) FROM cash_transaction tx
             JOIN "companies" company ON company.id = tx.company_id
             LEFT JOIN "cashflow_categories" category ON category.id = tx.cashflow_category_id
             WHERE '.self::UNCATEGORIZED.' AND tx.occurred_at >= :occurredFrom AND '.self::TRANSFER_LIKE,
            [
                'companyId' => $companyId,
                'unallocatedCodes' => [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED],
                'occurredFrom' => $occurredFrom->format('Y-m-d'),
                'transferPattern' => self::TRANSFER_PATTERN,
                'transferExclude' => self::TRANSFER_EXCLUDE_PATTERN,
            ],
            ['unallocatedCodes' => ArrayParameterType::STRING],
        );

        return new CashCategorizationStats(
            byStatus: array_map('intval', $byStatus),
            corrected: (int) ($edited['corrected'] ?? 0),
            confirmedByEdit: (int) ($edited['confirmed'] ?? 0),
            transferLikeSkipped: $transferLike,
        );
    }
}
