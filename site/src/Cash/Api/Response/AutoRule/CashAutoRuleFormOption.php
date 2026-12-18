<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use OpenApi\Attributes as OA;

/** Вариант выбора формы правила. Только схема OpenAPI. */
#[OA\Schema(schema: 'CashAutoRuleFormOption', required: ['value', 'label'], properties: [
    new OA\Property(property: 'value', type: 'string'),
    new OA\Property(property: 'label', type: 'string'),
])]
final readonly class CashAutoRuleFormOption
{
}
