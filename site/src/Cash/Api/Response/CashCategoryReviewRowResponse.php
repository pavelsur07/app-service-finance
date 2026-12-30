<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Application\DTO\CashCategoryReviewSuggestion;
use App\Cash\Enum\Review\CashCategoryReviewReason;
use App\Cash\Enum\Review\CashCategorySource;
use OpenApi\Attributes as OA;

/** Строка проверки статей: операция, её статья, чем подозрительна и что с ней решили. */
#[OA\Schema(
    schema: 'CashCategoryReviewRowResponse',
    required: ['id', 'version', 'undo_version', 'kind', 'occurred_at', 'amount', 'currency', 'direction', 'description', 'counterparty', 'category', 'source', 'multi_split', 'own', 'ai_category', 'ai_agrees', 'reasons', 'suggestions', 'verdict'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'version', description: 'Вернуть с вердиктом', type: 'string'),
        new OA\Property(property: 'undo_version', description: 'Вернуть с отменой решения', type: 'string'),
        new OA\Property(property: 'kind', type: 'string', enum: ['queue', 'sample']),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
        new OA\Property(property: 'amount', description: 'Без знака, decimal-строка', type: 'string'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'counterparty', type: 'string', nullable: true),
        new OA\Property(property: 'category', description: 'null — без статьи', type: 'string', nullable: true),
        new OA\Property(property: 'source', description: 'Кто поставил статью', type: 'string'),
        new OA\Property(property: 'multi_split', type: 'boolean'),
        new OA\Property(property: 'own', description: 'Статью последним ставил текущий пользователь', type: 'boolean'),
        new OA\Property(property: 'ai_category', type: 'string', nullable: true),
        new OA\Property(property: 'ai_agrees', type: 'boolean'),
        new OA\Property(property: 'reasons', type: 'array', items: new OA\Items(required: ['code', 'label'], properties: [
            new OA\Property(property: 'code', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'suggestions', type: 'array', items: new OA\Items(required: ['category_id', 'name', 'label', 'from_ai'], properties: [
            new OA\Property(property: 'category_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'label', type: 'string', example: 'ИИ 92% · обычно'),
            new OA\Property(property: 'from_ai', type: 'boolean'),
        ], type: 'object')),
        new OA\Property(property: 'verdict', type: 'string', enum: ['confirmed', 'corrected'], nullable: true),
    ],
)]
final readonly class CashCategoryReviewRowResponse
{
    /** @param array<string, true> $selectable ID статей, которые можно выбрать */
    public function __construct(private CashCategoryReviewRow $row, private array $selectable, private ?string $userId)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $row = $this->row;

        return [
            'id' => $row->transactionId,
            'version' => $row->categoryVersion(),
            'undo_version' => $row->decisionVersion(),
            'kind' => $row->kind->value,
            'occurred_at' => $row->occurredAt->format('Y-m-d'),
            'amount' => $row->amount,
            'currency' => $row->currency,
            'direction' => $row->direction->value,
            'description' => $row->description,
            'counterparty' => $row->counterpartyName,
            'category' => CashCategorySource::NONE === $row->source ? null : $row->categoryName,
            'source' => $row->source->label(),
            'multi_split' => $row->multiSplit,
            'own' => null !== $this->userId && $row->isSelfCheckFor($this->userId),
            'ai_category' => $row->aiCategoryName,
            'ai_agrees' => $row->aiAgrees(),
            'reasons' => self::reasons($row->reasons),
            'suggestions' => self::suggestions($row->suggestions($this->selectable)),
            'verdict' => $row->verdict?->value,
        ];
    }

    /**
     * @param list<CashCategoryReviewReason> $reasons
     *
     * @return list<array{code: string, label: string}>
     */
    public static function reasons(array $reasons): array
    {
        return array_map(static fn (CashCategoryReviewReason $reason): array => ['code' => $reason->value, 'label' => $reason->label()], $reasons);
    }

    /**
     * @param list<CashCategoryReviewSuggestion> $suggestions
     *
     * @return list<array{category_id: string, name: string, label: string, from_ai: bool}>
     */
    public static function suggestions(array $suggestions): array
    {
        return array_map(static fn (CashCategoryReviewSuggestion $s): array => ['category_id' => $s->categoryId, 'name' => $s->categoryName, 'label' => $s->label(), 'from_ai' => $s->fromAi], $suggestions);
    }
}
