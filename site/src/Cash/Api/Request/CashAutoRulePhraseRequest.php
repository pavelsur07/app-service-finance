<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashAutoRulePhraseRequest', required: ['target'], properties: [
    new OA\Property(property: 'target', description: '«{counterpartyId}/{INFLOW|OUTFLOW}/{categoryId}»', type: 'string'),
    new OA\Property(property: 'purpose', description: 'exclusion — фраза для исключения правила rule/revision', type: 'string', nullable: true),
    new OA\Property(property: 'rule', type: 'string', format: 'uuid', nullable: true),
    new OA\Property(property: 'revision', type: 'integer', nullable: true),
])]
final readonly class CashAutoRulePhraseRequest
{
    public function __construct(
        public string $target = '',
        public ?string $purpose = null,
        public ?string $rule = null,
        public ?int $revision = null,
    ) {
    }
}
