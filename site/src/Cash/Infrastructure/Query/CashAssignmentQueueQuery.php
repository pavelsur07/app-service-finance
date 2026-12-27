<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Query;

use App\Cash\Api\Request\CashAssignmentQueueRequest;
use App\Cash\Application\Service\AutoRule\CashAutoRuleSuggestions;
use App\Cash\Domain\Policy\CashPurposeKey;
use App\Cash\Enum\Transaction\CashAssignmentStatus as Status;
use App\Cash\Repository\Import\ImportLogRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use App\Shared\Domain\ValueObject\Money;

/**
 * Очередь разнесения: сводка по статусам, группы и строки из одной и той же выборки.
 * Только чтение. Число запросов не зависит от количества операций и групп.
 *
 * @phpstan-type Total array{currency: string, direction: string, count: int, amount: string}
 * @phpstan-type Suggestion array{source: 'ai'|'rule', id: string, name: string|null, category_id: string, category_name: string, confidence_percent: int|null, needs_review: bool}
 * @phpstan-type Row array{id: string, status: string, occurred_at: string, direction: string, currency: string, amount: string, open_amount: string, description: string|null, account: array{id: string, name: string}, counterparty: array{id: string, name: string}|null, project_name: string|null, suggestions: list<Suggestion>, conflict: bool, processing: bool, group: string}
 * @phpstan-type Subgroup array{key: string, sample: string|null, uniform: bool, count: int, amount: string, selectable: int, suggestion: Suggestion|null}
 * @phpstan-type Group array{counterparty: array{id: string, name: string}|null, direction: string, currency: string, count: int, amount: string, subgroups: list<Subgroup>, subgroups_total: int}
 */
final readonly class CashAssignmentQueueQuery
{
    /** Подгрупп одного контрагента в ответе; остальные видны строками. */
    private const int SUBGROUPS = 50;

    public function __construct(
        private CashTransactionRepository $transactions,
        private CashCategorizationQuery $categorization,
        private CashAutoRuleSuggestions $rules,
        private ImportLogRepository $imports,
    ) {
    }

    /**
     * @param array<string, string|null> $filters
     *
     * @return array{company_id: string, summary: array{statuses: list<array{status: string, count: int, totals: list<Total>}>, open_count: int, processing: int, conflicts: int, open_from: string|null}, import: array<string, mixed>|null, groups: list<Group>, rows: list<Row>, total: int, page: int, limit: int}
     */
    public function page(Company $company, array $filters, CashAssignmentQueueRequest $request, int $page, int $limit): array
    {
        $open = $this->open($company, $filters);
        $shown = array_values(array_filter($open, static fn (array $row): bool => match ($request->tab) {
            'suggested' => Status::SUGGESTED->value === $row['status'] && !$row['conflict'],
            'choice' => Status::UNASSIGNED->value === $row['status'] || (Status::SUGGESTED->value === $row['status'] && $row['conflict']),
            'unavailable' => \in_array($row['status'], [Status::LOCKED->value, Status::PARTS->value, Status::DOCUMENT->value], true),
            default => true,
        }));
        if (null !== $request->group) {
            $shown = array_values(array_filter($shown, static fn (array $row): bool => $row['group'] === $request->group));
        }
        $asRows = 'rows' === $request->view || null !== $request->group;
        $groups = $asRows ? [] : $this->groups($shown);
        $offset = ($page - 1) * $limit;

        return [
            // Остров сверяет её со своей: компанию могли сменить в соседней вкладке.
            'company_id' => (string) $company->getId(),
            'summary' => $this->summary($company, $filters, $open),
            'import' => $this->import($company, $filters['importId'] ?? null),
            'groups' => \array_slice($groups, $offset, $limit),
            'rows' => $asRows ? \array_slice($shown, $offset, $limit) : [],
            'total' => \count($asRows ? $shown : $groups),
            'page' => $page,
            'limit' => $limit,
        ];
    }

    /**
     * @param array<string, string|null> $filters
     *
     * @return list<Row>
     */
    private function open(Company $company, array $filters): array
    {
        $companyId = (string) $company->getId();
        $lock = $company->getFinanceLockBefore()?->format('Y-m-d');
        $rows = $this->transactions->assignmentRows($company, $filters, false);
        $parts = $this->transactions->assignmentRows($company, $filters, true);
        $available = array_values(array_filter($rows, static fn (array $row): bool => null === $lock || $row['occurredAt']->format('Y-m-d') >= $lock));
        // Узкая выборка (одна загрузка) не читает подсказки всей очереди компании.
        $ids = array_column($available, 'id');
        $ai = $this->categorization->shownSuggestions($companyId, \count($ids) > 1000 ? null : $ids);
        $requested = [] === $available ? [] : $this->categorization->requestedTransactions($companyId);
        $byRule = $this->rules->forQueue($company, $ids);

        $result = [];
        foreach ([[$rows, false], [$parts, true]] as [$source, $isParts]) {
            foreach ($source as $row) {
                $id = $row['id'];
                $locked = null !== $lock && $row['occurredAt']->format('Y-m-d') < $lock;
                $suggestions = [];
                $documented = !$isParts && (int) $row['documents'] > 0;
                if (!$locked && !$isParts && !$documented) {
                    foreach ($byRule[$id] ?? [] as $rule) {
                        $suggestions[] = ['source' => 'rule', 'id' => $rule['rule_id'], 'name' => $rule['rule_name'], 'category_id' => $rule['category_id'], 'category_name' => $rule['category_name'], 'confidence_percent' => null, 'needs_review' => false];
                    }
                    if (isset($ai[$id])) {
                        $suggestions[] = ['source' => 'ai', 'id' => $ai[$id]->id, 'name' => null, 'category_id' => $ai[$id]->categoryId, 'category_name' => $ai[$id]->categoryName, 'confidence_percent' => $ai[$id]->confidencePercent, 'needs_review' => $ai[$id]->needsReview];
                    }
                }
                $status = match (true) {
                    $locked => Status::LOCKED,
                    $isParts => Status::PARTS,
                    $documented => Status::DOCUMENT,
                    [] !== $suggestions => Status::SUGGESTED,
                    default => Status::UNASSIGNED,
                };
                $party = null === $row['counterpartyId'] ? null : ['id' => $row['counterpartyId'], 'name' => $row['counterpartyDisplayName'] ?? (string) $row['counterpartyName']];
                $purpose = null === $party ? null : CashPurposeKey::of($row['description']);
                $conflict = \count(array_unique(array_column($suggestions, 'category_id'))) > 1;
                $direction = $row['direction']->value;
                $result[] = [
                    'id' => $id,
                    'status' => $status->value,
                    'occurred_at' => $row['occurredAt']->format('Y-m-d'),
                    'direction' => $direction,
                    'currency' => $row['currency'],
                    'amount' => bcadd($row['amount'], '0', 2),
                    'open_amount' => bcadd($isParts ? (string) $row['openAmount'] : $row['amount'], '0', 2),
                    'description' => $row['description'],
                    'account' => ['id' => $row['accountId'], 'name' => $row['accountName']],
                    'counterparty' => $party,
                    'project_name' => $row['projectName'],
                    'suggestions' => $suggestions,
                    'conflict' => $conflict,
                    'processing' => Status::UNASSIGNED === $status && isset($requested[$id]),
                    // Нет устойчивого признака — ключ общий, но группа помечается как неоднородная.
                    // Недоступные — отдельно: группа выбирается либо целиком, либо никак.
                    'group' => sha1(json_encode([$companyId, $party['id'] ?? null, $direction, $row['currency'], $purpose, $status->isSelectable(), $conflict ? 'conflict' : ($suggestions[0]['category_id'] ?? null)], \JSON_THROW_ON_ERROR)),
                ];
            }
        }

        return $result;
    }

    /**
     * @param list<Row> $rows
     *
     * @return list<Group>
     */
    private function groups(array $rows): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $key = ($row['counterparty']['id'] ?? '').$row['direction'].$row['currency'];
            $groups[$key][$row['group']][] = $row;
        }
        $result = [];
        foreach ($groups as $subgroups) {
            $parts = [];
            foreach ($subgroups as $key => $items) {
                $first = $items[0];
                $uniform = null !== $first['counterparty'] && null !== CashPurposeKey::of($first['description']);
                $parts[] = [
                    'key' => (string) $key,
                    'sample' => $first['description'],
                    'uniform' => $uniform,
                    'count' => \count($items),
                    'amount' => self::sum($items),
                    'selectable' => \count(array_filter($items, static fn (array $row): bool => Status::from($row['status'])->isSelectable())),
                    'suggestion' => $first['conflict'] ? null : ($first['suggestions'][0] ?? null),
                ];
            }
            usort($parts, static fn (array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcmp($a['key'], $b['key']));
            $all = array_merge(...array_values($subgroups));
            $result[] = [
                'counterparty' => $all[0]['counterparty'],
                'direction' => $all[0]['direction'],
                'currency' => $all[0]['currency'],
                'count' => \count($all),
                'amount' => self::sum($all),
                'subgroups' => \array_slice($parts, 0, self::SUBGROUPS),
                'subgroups_total' => \count($parts),
            ];
        }
        usort($result, static fn (array $a, array $b): int => $b['count'] <=> $a['count']
            ?: strcmp($a['counterparty']['name'] ?? '', $b['counterparty']['name'] ?? '')
            ?: strcmp($a['direction'].$a['currency'], $b['direction'].$b['currency']));

        return $result;
    }

    /**
     * @param array<string, string|null> $filters
     * @param list<Row> $open
     *
     * @return array{statuses: list<array{status: string, count: int, totals: list<Total>}>, open_count: int, processing: int, conflicts: int, open_from: string|null}
     */
    private function summary(Company $company, array $filters, array $open): array
    {
        /** @var array<string, array<string, Total>> $totals */
        $totals = [Status::TRANSFER->value => self::keyed($this->transactions->assignmentTotals($company, $filters, true))];
        $assigned = self::keyed($this->transactions->assignmentTotals($company, $filters, false));
        foreach ($open as $row) {
            $key = $row['currency'].$row['direction'];
            $total = $totals[$row['status']][$key] ?? ['currency' => $row['currency'], 'direction' => $row['direction'], 'count' => 0, 'amount' => '0.00'];
            $totals[$row['status']][$key] = array_replace($total, ['count' => $total['count'] + 1, 'amount' => self::add($total['amount'], $row['open_amount'], $row['currency'])]);
            if (isset($assigned[$key])) {
                --$assigned[$key]['count'];
                $assigned[$key]['amount'] = self::add($assigned[$key]['amount'], '-'.$row['open_amount'], $row['currency']);
            }
        }
        $totals[Status::ASSIGNED->value] = array_filter($assigned, static fn (array $total): bool => $total['count'] > 0 || 0 !== bccomp($total['amount'], '0', 2));

        $statuses = [];
        foreach (Status::cases() as $status) {
            if (Status::DELETED === $status) {
                continue;
            }
            $list = $totals[$status->value] ?? [];
            ksort($list);
            $statuses[] = ['status' => $status->value, 'count' => array_sum(array_column($list, 'count')), 'totals' => array_values($list)];
        }

        return [
            'statuses' => $statuses,
            'open_count' => \count($open),
            'processing' => \count(array_filter($open, static fn (array $row): bool => $row['processing'])),
            'conflicts' => \count(array_filter($open, static fn (array $row): bool => $row['conflict'])),
            'open_from' => $company->getFinanceLockBefore()?->format('Y-m-d'),
        ];
    }

    /** @return array<string, mixed>|null */
    private function import(Company $company, ?string $importId): ?array
    {
        $companyId = (string) $company->getId();
        $log = null === $importId ? null : $this->imports->findOneByIdAndCompanyId($importId, $companyId);
        if (null === $log) {
            return null;
        }
        $file = $log->getFileName();

        return [
            'id' => $log->getId(),
            'source' => $log->getSource(),
            // Банковская загрузка хранит в имени файла служебный JSON.
            'file_name' => null === $file || str_starts_with($file, '{') ? null : $file,
            'started_at' => $log->getStartedAt()->format(\DATE_ATOM),
            'finished' => null !== $log->getFinishedAt(),
            'source_rows' => $log->getSourceRows(),
            'created' => $log->getCreatedCount(),
            'matched' => $log->getMatchedCount(),
            'duplicates' => $log->getSkippedDuplicates(),
            'errors' => $log->getErrorsCount(),
            'skipped' => $log->getSkippedCount(),
            'deleted_later' => $this->transactions->countDeletedByImport($companyId, $log->getId()),
        ];
    }

    /** @param list<Row> $rows */
    private static function sum(array $rows): string
    {
        return array_reduce($rows, static fn (string $sum, array $row): string => self::add($sum, $row['open_amount'], $row['currency']), '0.00');
    }

    private static function add(string $left, string $right, string $currency): string
    {
        return Money::fromString($left, $currency)->add(Money::fromString($right, $currency))->toDecimalString();
    }

    /**
     * @param list<Total> $totals
     *
     * @return array<string, Total>
     */
    private static function keyed(array $totals): array
    {
        return array_combine(array_map(static fn (array $total): string => $total['currency'].$total['direction'], $totals), $totals);
    }
}
