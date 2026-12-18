<?php

declare(strict_types=1);

namespace App\Cash\Api\Response\AutoRule;

use OpenApi\Attributes as OA;

/** Ссылка на правило. Только схема OpenAPI. */
#[OA\Schema(schema: 'CashAutoRuleRef', required: ['id', 'name'], properties: [
    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
    new OA\Property(property: 'name', type: 'string'),
])]
final readonly class CashAutoRuleRef
{
}
