<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use App\Cash\Infrastructure\Query\CashAutoRuleRunStore;
use OpenApi\Attributes as OA;

/**
 * Запуск автоправил за период: предпросмотр до подтверждения, фактический итог — после.
 *
 * @phpstan-import-type FilterData from CashAutoRuleRunStore
 * @phpstan-import-type ItemRow from CashAutoRuleRunStore
 */
#[OA\Schema(
    schema: 'CashAutoRuleRunResponse',
    required: ['id', 'filter', 'confirmed_at', 'can_confirm', 'dispatch_failed', 'pending', 'counts', 'totals', 'reasons', 'totals_by_reason', 'items', 'total', 'page', 'limit'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'filter', required: ['from', 'to', 'mode', 'accounts', 'rules'], properties: [
            new OA\Property(property: 'from', type: 'string', format: 'date'),
            new OA\Property(property: 'to', type: 'string', format: 'date'),
            new OA\Property(property: 'mode', type: 'string', enum: ['safe', 'replace_auto_assigned']),
            new OA\Property(property: 'accounts', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'rules', type: 'array', items: new OA\Items(type: 'string')),
        ], type: 'object'),
        new OA\Property(property: 'confirmed_at', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'can_confirm', description: 'Автор предпросмотра с правом записи', type: 'boolean'),
        new OA\Property(property: 'dispatch_failed', description: 'Часть операций не ушла в очередь', type: 'boolean'),
        new OA\Property(property: 'pending', type: 'integer'),
        new OA\Property(property: 'counts', type: 'array', items: new OA\Items(required: ['status', 'count'], properties: [
            new OA\Property(property: 'status', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
        ], type: 'object')),
        new OA\Property(property: 'totals', type: 'array', items: new OA\Items(required: ['currency', 'direction', 'count', 'amount'], properties: [
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'reasons', type: 'array', items: new OA\Items(required: ['reason', 'count'], properties: [
            new OA\Property(property: 'reason', type: 'string'),
            new OA\Property(property: 'count', type: 'integer'),
        ], type: 'object')),
        new OA\Property(property: 'totals_by_reason', type: 'array', items: new OA\Items(required: ['reason', 'currency', 'direction', 'count', 'amount'], properties: [
            new OA\Property(property: 'reason', type: 'string'),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'count', type: 'integer'),
            new OA\Property(property: 'amount', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['transaction_id', 'occurred_at', 'amount', 'currency', 'direction', 'result', 'changes', 'issues', 'reasons'], properties: [
            new OA\Property(property: 'transaction_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'currency', type: 'string'),
            new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
            new OA\Property(property: 'result', description: 'to_apply — план до подтверждения, иначе статус строки', type: 'string'),
            new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['field', 'before', 'after', 'rule', 'revision'], properties: [
                new OA\Property(property: 'field', type: 'string'),
                new OA\Property(property: 'before', type: 'string', nullable: true),
                new OA\Property(property: 'after', type: 'string', nullable: true),
                new OA\Property(property: 'rule', type: 'string'),
                new OA\Property(property: 'revision', type: 'integer'),
            ], type: 'object')),
            new OA\Property(property: 'issues', type: 'array', items: new OA\Items(type: 'string')),
            new OA\Property(property: 'reasons', type: 'array', items: new OA\Items(type: 'string')),
        ], type: 'object')),
        new OA\Property(property: 'total', type: 'integer'),
        new OA\Property(property: 'page', type: 'integer'),
        new OA\Property(property: 'limit', type: 'integer'),
    ],
)]
final readonly class CashAutoRuleRunResponse
{
    /**
     * @param FilterData                                                                                   $filter
     * @param array<string, int>                                                                           $counts
     * @param list<array{currency: string, direction: string, count: int, amount: string}>                 $totals
     * @param array<string, int>                                                                           $reasons
     * @param list<array{reason: string, currency: string, direction: string, count: int, amount: string}> $totalsByReason
     * @param list<ItemRow>                                                                                $items
     */
    public function __construct(
        private string $id,
        private array $filter,
        private ?string $confirmedAt,
        private bool $canConfirm,
        private bool $dispatchFailed,
        private array $counts,
        private array $totals,
        private array $reasons,
        private array $totalsByReason,
        private array $items,
        private int $total,
        private int $page,
        private int $limit,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $pending = $this->counts['pending'] ?? 0;

        return [
            'id' => $this->id,
            'filter' => $this->filter,
            'confirmed_at' => null === $this->confirmedAt ? null : self::moment($this->confirmedAt),
            'can_confirm' => $this->canConfirm,
            'dispatch_failed' => $this->dispatchFailed && $pending > 0,
            'pending' => $pending,
            'counts' => self::pairs('status', $this->counts),
            'totals' => $this->totals,
            'reasons' => self::pairs('reason', $this->reasons),
            'totals_by_reason' => $this->totalsByReason,
            'items' => array_map($this->item(...), $this->items),
            'total' => $this->total,
            'page' => $this->page,
            'limit' => $this->limit,
        ];
    }

    public static function moment(string $value): string
    {
        return (new \DateTimeImmutable($value))->format(\DateTimeInterface::ATOM);
    }

    /**
     * @param ItemRow $row
     *
     * @return array<string, mixed>
     */
    private function item(array $row): array
    {
        /** @var array{reasons?: list<string>, changes?: array<string, array{before: ?string, after: ?string, rule: string, revision: int}>, category_issue?: ?string, pair_issue?: ?string} $details */
        $details = $row['details'];
        $changes = [];
        foreach ($details['changes'] ?? [] as $field => $change) {
            $changes[] = ['field' => $field, 'before' => $change['before'], 'after' => $change['after'], 'rule' => $change['rule'], 'revision' => $change['revision']];
        }

        return [
            'transaction_id' => $row['transaction_id'],
            'occurred_at' => $row['occurred_at'],
            'amount' => $row['amount'],
            'currency' => $row['currency'],
            'direction' => $row['direction'],
            'result' => null === $this->confirmedAt && null !== $row['fingerprint'] ? 'to_apply' : $row['status'],
            'changes' => $changes,
            'issues' => array_values(array_filter([$details['category_issue'] ?? null, $details['pair_issue'] ?? null])),
            'reasons' => $details['reasons'] ?? [],
        ];
    }

    /**
     * @param array<string, int> $counts
     *
     * @return list<array<string, int|string>>
     */
    private static function pairs(string $key, array $counts): array
    {
        $pairs = [];
        foreach ($counts as $name => $count) {
            $pairs[] = [$key => $name, 'count' => $count];
        }

        return $pairs;
    }
}
