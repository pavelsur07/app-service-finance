<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Application\DTO\CashCategoryReviewGroup;
use App\Cash\Application\DTO\CashCategoryReviewRow;
use App\Cash\Enum\Review\CashCategorySource;
use OpenApi\Attributes as OA;

/** Нерешённые операции одного контрагента с одной статьёй: решаются одним вердиктом. */
#[OA\Schema(
    schema: 'CashCategoryReviewGroupResponse',
    required: ['counterparty', 'category', 'amount', 'currency', 'direction', 'count', 'operations', 'reasons', 'suggestions'],
    properties: [
        new OA\Property(property: 'counterparty', type: 'string', nullable: true),
        new OA\Property(property: 'category', description: 'null — без статьи', type: 'string', nullable: true),
        new OA\Property(property: 'amount', description: 'Сумма всех операций группы', type: 'string'),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
        new OA\Property(property: 'count', description: 'Всего операций; за раз решаются operations', type: 'integer'),
        new OA\Property(property: 'operations', type: 'array', items: new OA\Items(required: ['id', 'version', 'occurred_at', 'amount', 'description', 'ai_category'], properties: [
            new OA\Property(property: 'id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'version', type: 'string'),
            new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
            new OA\Property(property: 'amount', type: 'string'),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'ai_category', type: 'string', nullable: true),
        ], type: 'object')),
        new OA\Property(property: 'reasons', type: 'array', items: new OA\Items(required: ['code', 'label'], properties: [
            new OA\Property(property: 'code', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'suggestions', type: 'array', items: new OA\Items(required: ['category_id', 'name', 'label', 'from_ai'], properties: [
            new OA\Property(property: 'category_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'label', type: 'string'),
            new OA\Property(property: 'from_ai', type: 'boolean'),
        ], type: 'object')),
    ],
)]
final readonly class CashCategoryReviewGroupResponse
{
    /** @param array<string, true> $selectable ID статей, которые можно выбрать */
    public function __construct(private CashCategoryReviewGroup $group, private array $selectable)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $first = $this->group->first();

        return [
            'counterparty' => $first->counterpartyName,
            'category' => CashCategorySource::NONE === $first->source ? null : $first->categoryName,
            'amount' => $this->group->amount,
            'currency' => $first->currency,
            'direction' => $first->direction->value,
            'count' => $this->group->count,
            'operations' => array_map(static fn (CashCategoryReviewRow $row): array => [
                'id' => $row->transactionId,
                'version' => $row->categoryVersion(),
                'occurred_at' => $row->occurredAt->format('Y-m-d'),
                'amount' => $row->amount,
                'description' => $row->description,
                'ai_category' => $row->aiCategoryName,
            ], $this->group->rows),
            'reasons' => CashCategoryReviewRowResponse::reasons($this->group->reasons()),
            'suggestions' => CashCategoryReviewRowResponse::suggestions($this->group->suggestions($this->selectable)),
        ];
    }
}
