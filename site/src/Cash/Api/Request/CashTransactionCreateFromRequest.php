<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashTransactionCreateFromRequest', properties: [
    new OA\Property(property: 'confirmed', description: 'Пользователь подтвердил создание без полного маппинга статей ОПиУ', type: 'boolean', default: false),
])]
final readonly class CashTransactionCreateFromRequest
{
    public function __construct(
        public bool $confirmed = false,
    ) {
    }
}
