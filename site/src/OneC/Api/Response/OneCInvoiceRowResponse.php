<?php

declare(strict_types=1);

namespace App\OneC\Api\Response;

use App\OneC\Enum\InvoiceStatus;
use OpenApi\Attributes as OA;

/** Строка реестра счетов; суммы — decimal-строки, как их передала 1С. */
#[OA\Schema(
    schema: 'OneCInvoiceRowResponse',
    required: ['organization_id', 'id', 'number', 'date', 'due_date', 'counterparty', 'amount', 'currency', 'paid_amount', 'status', 'posted'],
    properties: [
        new OA\Property(property: 'organization_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'number', type: 'string', nullable: true),
        new OA\Property(property: 'date', type: 'string', format: 'date'),
        new OA\Property(property: 'due_date', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'counterparty', type: 'string', nullable: true),
        new OA\Property(property: 'amount', type: 'string', example: '120000.00'),
        new OA\Property(property: 'currency', type: 'string', nullable: true),
        new OA\Property(property: 'paid_amount', description: 'null — оплата неизвестна', type: 'string', nullable: true),
        new OA\Property(property: 'status', type: 'string', enum: ['not_paid', 'partially_paid', 'paid', 'cancelled', 'unknown']),
        new OA\Property(property: 'posted', type: 'boolean'),
    ],
)]
final readonly class OneCInvoiceRowResponse
{
    /**
     * @param array<string, mixed> $doc счёт из 1С без изменений
     *
     * @return array{organization_id: string, id: string, number: string|null, date: string, due_date: string|null, counterparty: string|null, amount: string, currency: string|null, paid_amount: string|null, status: string, posted: bool}
     */
    public static function fromDocument(array $doc, bool $cancelled): array
    {
        return [
            'organization_id' => $doc['organization_guid'],
            'id' => $doc['guid'],
            'number' => ($doc['number'] ?? '') ?: null,
            'date' => $doc['date'],
            'due_date' => $doc['due_date'] ?? null,
            'counterparty' => $doc['counterparty']['name'] ?? null,
            'amount' => $doc['amount'],
            'currency' => ($doc['currency'] ?? '') ?: null,
            'paid_amount' => $doc['paid_amount'] ?? null,
            'status' => InvoiceStatus::of($cancelled, $doc['status'] ?? null)->value,
            'posted' => $doc['posted'],
        ];
    }
}
