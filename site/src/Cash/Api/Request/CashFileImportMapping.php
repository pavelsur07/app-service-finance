<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;

/** Колонка файла для каждого поля операции; null — не используется. Проверяет CashFileMappingValidator. */
#[OA\Schema(schema: 'CashFileImportMapping', required: ['date', 'amount', 'inflow', 'outflow', 'counterparty', 'description', 'currency', 'doc_number'], properties: [
    new OA\Property(property: 'date', type: 'string', nullable: true),
    new OA\Property(property: 'amount', description: 'Сумма со знаком; не используется вместе с приходом или расходом', type: 'string', nullable: true),
    new OA\Property(property: 'inflow', type: 'string', nullable: true),
    new OA\Property(property: 'outflow', type: 'string', nullable: true),
    new OA\Property(property: 'counterparty', type: 'string', nullable: true),
    new OA\Property(property: 'description', type: 'string', nullable: true),
    new OA\Property(property: 'currency', type: 'string', nullable: true),
    new OA\Property(property: 'doc_number', type: 'string', nullable: true),
], type: 'object')]
final readonly class CashFileImportMapping
{
}
