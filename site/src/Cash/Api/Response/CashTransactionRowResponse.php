<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use OpenApi\Attributes as OA;

/**
 * Строка списка операций ДДС для острова. Все решения (статус ОПиУ, «Создать на основании»)
 * приняты сервером — клиент только показывает.
 */
#[OA\Schema(
    schema: 'CashTransactionRowResponse',
    required: ['id', 'occurred_at', 'pnl_reason', 'center_id', 'category_id', 'unallocated', 'matched_amount', 'amount', 'currency', 'direction', 'account', 'categories', 'splits_count', 'project', 'counterparty', 'description', 'transfer_id', 'refund', 'pnl_status', 'create_from', 'ai_suggestion', 'ai_auto_applied_confidence'],
    properties: [
        new OA\Property(property: 'pnl_reason', type: 'string', nullable: true),
        new OA\Property(property: 'center_id', type: 'string', nullable: true),
        new OA\Property(property: 'category_id', type: 'string', nullable: true),
        new OA\Property(property: 'unallocated', type: 'boolean'),
        new OA\Property(property: 'matched_amount', type: 'string', nullable: true),
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
        new OA\Property(property: 'amount', description: 'Без знака, decimal-строка', type: 'string', example: '85000.00'),
        new OA\Property(property: 'currency', type: 'string', example: 'RUB'),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
        new OA\Property(property: 'account', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object'),
        new OA\Property(property: 'categories', description: 'Статьи строк разбивки', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'splits_count', type: 'integer'),
        new OA\Property(property: 'project', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'counterparty', required: ['id', 'name'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', description: 'Показываемое имя (displayName ?? name)', type: 'string'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'transfer_id', description: 'Операция — нога перевода', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'refund', description: 'Связь ДДС и решение по ОПиУ по всем связанным возвратам', required: ['status', 'decision'], properties: [
            new OA\Property(property: 'status', type: 'string', enum: ['refund', 'full', 'partial']),
            new OA\Property(property: 'decision', type: 'string', enum: ['pending', 'reverse', 'exclude', 'keep', 'mixed']),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'pnl_status', type: 'string', enum: ['violated', 'done', 'available', 'unavailable']),
        new OA\Property(property: 'create_from', description: 'null — пункт «Создать на основании» не показывается', required: ['allowed', 'reason'], properties: [
            new OA\Property(property: 'allowed', type: 'boolean'),
            new OA\Property(property: 'reason', type: 'string', nullable: true),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'ai_suggestion', required: ['id', 'category_name', 'confidence_percent', 'needs_review'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'category_name', type: 'string'),
            new OA\Property(property: 'confidence_percent', type: 'integer'),
            new OA\Property(property: 'needs_review', type: 'boolean'),
        ], type: 'object', nullable: true),
        new OA\Property(property: 'ai_auto_applied_confidence', description: 'Статья проставлена ИИ автоматически, %', type: 'integer', nullable: true),
    ],
)]
final readonly class CashTransactionRowResponse
{
    /**
     * @param array{id: string, name: string} $account
     * @param list<string> $categories
     * @param array{id: string, name: string}|null $project
     * @param array{id: string, name: string}|null $counterparty
     * @param array{status:string, decision:string}|null $refund
     * @param array{allowed: bool, reason: string|null}|null $createFrom
     * @param array{id: string, category_name: string, confidence_percent: int, needs_review: bool}|null $aiSuggestion
     */
    public function __construct(
        private string $id,
        private ?string $pnlReason,
        private ?string $centerId,
        private ?string $categoryId,
        private bool $unallocated,
        private ?string $matchedAmount,
        private string $occurredAt,
        private string $amount,
        private string $currency,
        private string $direction,
        private array $account,
        private array $categories,
        private int $splitsCount,
        private ?array $project,
        private ?array $counterparty,
        private ?string $description,
        private ?string $transferId,
        private ?array $refund,
        private string $pnlStatus,
        private ?array $createFrom,
        private ?array $aiSuggestion,
        private ?int $aiAutoAppliedConfidence,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'pnl_reason' => $this->pnlReason,
            'center_id' => $this->centerId,
            'category_id' => $this->categoryId,
            'unallocated' => $this->unallocated,
            'matched_amount' => $this->matchedAmount,
            'occurred_at' => $this->occurredAt,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'direction' => $this->direction,
            'account' => $this->account,
            'categories' => $this->categories,
            'splits_count' => $this->splitsCount,
            'project' => $this->project,
            'counterparty' => $this->counterparty,
            'description' => $this->description,
            'transfer_id' => $this->transferId,
            'refund' => $this->refund,
            'pnl_status' => $this->pnlStatus,
            'create_from' => $this->createFrom,
            'ai_suggestion' => $this->aiSuggestion,
            'ai_auto_applied_confidence' => $this->aiAutoAppliedConfidence,
        ];
    }
}
