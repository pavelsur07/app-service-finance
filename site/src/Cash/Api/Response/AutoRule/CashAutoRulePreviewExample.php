<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use OpenApi\Attributes as OA;

/** Пример операции в блоках предпросмотра. Только схема OpenAPI: значения собирает CashAutoRulePreviewView. */
#[OA\Schema(schema: 'CashAutoRulePreviewExample', required: ['id', 'occurred_at', 'amount', 'currency', 'description', 'detail'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
    new OA\Property(property: 'amount', description: 'Как в БД, без знака', type: 'string'),
    new OA\Property(property: 'currency', type: 'string'),
    new OA\Property(property: 'description', type: 'string', nullable: true),
    new OA\Property(property: 'detail', description: 'Пояснение, например «Старое → Новое»; пусто — не показывать', type: 'string'),
])]
final readonly class CashAutoRulePreviewExample
{
}
