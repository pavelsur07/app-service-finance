<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Domain\Policy\AccrualPosting;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Finance\Facade\FinanceFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/**
 * Полнота начислений: каждый документ ОПиУ с месяца начала проведён в Балансе с теми же строками.
 *
 * @phpstan-type AccrualReport array{from:string,date:string,total:int,missing:int,matched:bool,ready:list<string>,issues:array<string,string>,cost:string,manualProfit:int,manual:int,manualSum:string,manualPartial:int,manualIssues:array<string,string>,digest:string}
 */
final readonly class AccrualReconciliation
{
    /** Столько документов ставится в очередь за раз. */
    public const int BATCH = 500;

    public function __construct(private Connection $db, private BalanceAccess $access, private CashPostingSettings $settings, private LedgerQuery $query, private FinanceFacade $finance, private AccrualCalculator $calculator)
    {
    }

    /** @phpstan-impure
     * @return AccrualReport|null null — начисления не включены или начинаются позже даты
     */
    public function report(string $companyId, string $date): ?array
    {
        $book = $this->query->book($companyId);
        $settings = $this->settings->read($companyId);
        $from = $settings['accrualFrom'] ?? null;
        if (!$book || null === $from || $from > $date) {
            return null;
        }
        $choices = $this->settings->choices($companyId);
        $closed = $this->query->closedThrough($companyId);
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$companyId, $from, $date, $settings['revision'], $closed], \JSON_THROW_ON_ERROR));
        $total = $missing = 0;
        $cost = '0.00';
        $ready = $retry = $issues = $counted = $byHand = $manualIssues = [];
        $manual = $manualPartial = 0;
        $manualSum = '0.00';
        $last = null;
        do {
            $documents = array_column($this->finance->accrualDocuments($companyId, $from, $date, after: $last, limit: self::BATCH), null, 'id');
            $last = end($documents) ?: null;
            $states = $this->states($companyId, array_keys($documents));
            foreach ($this->calculator->calculate($companyId, array_values($documents), $book, $settings, $choices) as $id => $lines) {
                $document = $documents[$id];
                ++$total;
                $state = $states[$id] ?? null;
                $cost = bcadd($cost, AccrualPosting::excludedCost($document), 2);
                // Закрытый месяц проведён по правилам своего времени. Правку самого документа
                // отметит очередь (`due`), смену правил и формул ОПиУ прошлое не повторяет.
                if (isset($state['fingerprint']) && !isset($state['due']) && !isset($state['failure'])
                    && $document->date <= $closed && ($state['operation_date'] ?? $document->date) <= $closed) {
                    continue;
                }
                // Сервис такой документ не проведёт: предупреждаем, но месяц закрыть не мешаем.
                // Прежняя проводка — расхождение: её отменяет передача на проведение.
                if (null !== $document->manual && !isset($state['document_id']) && !isset($state['due'])) {
                    $byHand[$id] = true;
                    if ($document->date > $closed) {
                        ++$manual;
                        $manualPartial += (int) $document->partial;
                        $effect = AccrualPosting::effect($document);
                        $manualSum = bcadd($manualSum, $effect, 2);
                        hash_update($hash, json_encode([$id, $document->date, $document->manual, $effect, $document->partial], \JSON_THROW_ON_ERROR));
                        if (count($manualIssues) < 100) {
                            $manualIssues[$id] = $document->date.' · '.$document->manual;
                        }
                    }
                    continue;
                }
                $issue = match (true) {
                    null !== $document->manual && !isset($state['due']) => 'Отменить прежнее начисление: документ проводят вручную',
                    $lines instanceof BalanceLedgerException => $lines->getMessage(),
                    isset($state['due']) => 'Ожидает обработки',
                    isset($state['failure']) => (string) $state['failure'],
                    ProcessCashPostingAction::fingerprint($document->date, $lines) === ($state['fingerprint'] ?? null) => null,
                    isset($state['document_id']) => 'Заменить начисление',
                    [] === $lines => null,
                    default => 'Создать начисление',
                };
                if (null === $issue) {
                    continue;
                }
                ++$missing;
                $counted[$id] = true;
                if ($document->date <= $closed || ($state['operation_date'] ?? $document->date) <= $closed) {
                    $issue = 'Период закрыт. Проверьте дату документа ОПиУ.';
                } elseif ((!$lines instanceof BalanceLedgerException || null !== $document->manual) && !isset($state['due']) && count(isset($state['failure']) ? $retry : $ready) < self::BATCH) {
                    // Повторы отказов — в конце порции: иначе они заслонят необработанную историю.
                    isset($state['failure']) ? $retry[] = $id : $ready[] = $id;
                }
                hash_update($hash, json_encode([$id, $document->date, $issue, $lines instanceof BalanceLedgerException ? null : $lines], \JSON_THROW_ON_ERROR));
                if (count($issues) < 100) {
                    $issues[$id] = $document->date.' · '.$issue;
                }
            }
            // Неполная порция не последняя: её документ могли удалить во время чтения.
        } while ([] !== $documents);
        // Удалённый или перенесённый документ в выборку ОПиУ не попадёт, а проводка ещё стоит.
        // Очередь читается последней: правка и удаление, совершённые во время сверки, уже видны здесь.
        $cursor = '00000000-0000-0000-0000-000000000000';
        do {
            $pending = $this->pending($companyId, $cursor);
            $active = [] === $pending ? [] : array_column($this->finance->accrualDocuments($companyId, $from, $date, array_keys($pending)), 'id', 'id');
            foreach ($pending as $id => $state) {
                $cursor = $id;
                if (isset($counted[$id]) || (isset($byHand[$id]) && null === $state['due']) || (!isset($active[$id]) && (null === $state['operation_date'] || $state['operation_date'] > $date))) {
                    continue;
                }
                ++$missing;
                hash_update($hash, json_encode([$id, $state], \JSON_THROW_ON_ERROR));
                if (count($issues) < 100) {
                    $issues[$id] = min($state['operation_date'] ?? $date, $date).' · '.($state['failure'] ?? 'Ожидает обработки');
                }
                if (null === $state['due'] && !isset($active[$id]) && $state['operation_date'] > $closed && count($retry) < self::BATCH) {
                    $retry[] = $id;
                }
            }
        } while (self::BATCH === count($pending));
        // Прибыль, введённая руками за те же месяцы, — вероятный двойной учёт: показываем, решает владелец.
        $profitOperations = $this->db->fetchFirstColumn(<<<'SQL'
            SELECT DISTINCT o.id FROM balance_operations o
            JOIN balance_operation_lines l ON l.company_id=o.company_id AND l.operation_id=o.id
            JOIN balance_accounts a ON a.company_id=l.company_id AND a.id=l.account_id
            WHERE o.company_id=? AND o.status='posted' AND o.kind IN ('operation','correction') AND a.code=? AND o.operation_date BETWEEN ? AND ?
              AND o.request_key NOT LIKE 'accrual:%'
              AND NOT EXISTS (SELECT 1 FROM balance_operations r WHERE r.company_id=o.company_id AND r.original_operation_id=o.id AND r.status='posted')
            ORDER BY o.id
            SQL, [$companyId, AccrualCalculator::PROFIT_ACCOUNT, $from, $date]);
        hash_update($hash, json_encode($profitOperations, \JSON_THROW_ON_ERROR));

        return ['from' => $from, 'date' => $date, 'total' => $total, 'missing' => $missing, 'matched' => 0 === $missing, 'ready' => array_slice([...$ready, ...$retry], 0, self::BATCH), 'issues' => $issues, 'cost' => $cost, 'manualProfit' => count($profitOperations), 'manual' => $manual, 'manualSum' => $manualSum, 'manualPartial' => $manualPartial, 'manualIssues' => $manualIssues, 'digest' => hash_final($hash)];
    }

    /** Ставит в очередь проверенные документы; возвращает их число. */
    public function transfer(string $companyId, string $actor, string $date, string $digest): int
    {
        return $this->db->transactional(function () use ($companyId, $actor, $date, $digest): int {
            $this->access->lockForMutation($companyId, $actor, 'manage');
            $book = $this->db->fetchAssociative('SELECT id FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId]);
            if (!$book || $actor !== $this->settings->read($companyId)['owner']) {
                throw new BalanceLedgerException('Включите проведение от своего имени.');
            }
            $report = $this->report($companyId, min($date, CashPostingSettings::today())) ?? throw new BalanceLedgerException('Сначала включите начисления.');
            if (!hash_equals($report['digest'], $digest)) {
                throw new BalanceLedgerException('Данные изменились. Повторите проверку.', 409);
            }
            if ([] === $report['ready']) {
                return 0;
            }
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO balance_accrual_sources (company_id,source_id,due)
                SELECT ?,id::uuid,CURRENT_TIMESTAMP FROM jsonb_array_elements_text(?::jsonb) AS src(id)
                ON CONFLICT(company_id,source_id) DO UPDATE SET due=CURRENT_TIMESTAMP
                SQL, [$companyId, json_encode($report['ready'], \JSON_THROW_ON_ERROR)]);
            $this->db->insert('balance_audit_events', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'book', 'object_id' => $book['id'],
                'author_id' => $actor, 'action' => 'accrual_history', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'changes' => json_encode(['through' => $date, 'count' => count($report['ready']), 'digest' => $digest], \JSON_THROW_ON_ERROR),
            ]);

            return count($report['ready']);
        });
    }

    /** @return array<string, array<string, mixed>> порция неразобранных проводок после `$cursor` */
    private function pending(string $companyId, string $cursor): array
    {
        /** @var array<string, array<string, mixed>> $rows */
        $rows = $this->db->fetchAllAssociativeIndexed('SELECT s.source_id,s.failure,s.due,o.operation_date FROM balance_accrual_sources s
            LEFT JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id
            WHERE s.company_id=? AND s.source_id>? AND (s.failure IS NOT NULL OR s.due IS NOT NULL)
            ORDER BY s.source_id LIMIT '.self::BATCH, [$companyId, $cursor]);

        return $rows;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array<string, mixed>>
     */
    private function states(string $companyId, array $ids): array
    {
        /** @var array<string, array<string, mixed>> $rows */
        $rows = [] === $ids ? [] : $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT s.source_id,s.document_id,s.fingerprint,s.failure,s.due,o.operation_date FROM balance_accrual_sources s
            LEFT JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id
            WHERE s.company_id=? AND s.source_id IN (?)
            SQL, [$companyId, $ids], [ParameterType::STRING, ArrayParameterType::STRING]);

        return $rows;
    }
}
