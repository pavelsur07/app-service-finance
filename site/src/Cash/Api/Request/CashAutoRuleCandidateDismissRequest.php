<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashAutoRuleCandidateDismissRequest', required: ['key'], properties: [
    new OA\Property(property: 'key', description: 'Ключ кандидата, 64 hex', type: 'string'),
    new OA\Property(property: 'search', description: 'Поиск фразы, из проверки которого отклоняется кандидат', type: 'string', nullable: true),
])]
final readonly class CashAutoRuleCandidateDismissRequest
{
    public function __construct(
        public string $key = '',
        public ?string $search = null,
    ) {
    }
}
