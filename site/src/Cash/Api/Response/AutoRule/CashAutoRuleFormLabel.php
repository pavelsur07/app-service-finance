<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use OpenApi\Attributes as OA;

/** Подпись, подсказка и пустой вариант поля формы правила. Только схема OpenAPI. */
#[OA\Schema(schema: 'CashAutoRuleFormLabel', required: ['label', 'help', 'placeholder'], properties: [
    new OA\Property(property: 'label', type: 'string', nullable: true),
    new OA\Property(property: 'help', type: 'string', nullable: true),
    new OA\Property(property: 'placeholder', type: 'string', nullable: true),
])]
final readonly class CashAutoRuleFormLabel
{
}
