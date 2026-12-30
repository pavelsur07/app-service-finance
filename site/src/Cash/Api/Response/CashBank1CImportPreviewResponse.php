<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Http\CashImportSessionState;
use OpenApi\Attributes as OA;

#[OA\Schema(schema: 'CashBank1CImportPreviewResponse', required: ['preview_id', 'file_name', 'account_name', 'account_number', 'items', 'total', 'page', 'limit'], properties: [
    new OA\Property(property: 'preview_id', type: 'string'),
    new OA\Property(property: 'file_name', type: 'string', nullable: true),
    new OA\Property(property: 'account_name', type: 'string'),
    new OA\Property(property: 'account_number', type: 'string', nullable: true),
    new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['date', 'doc_type', 'doc_number', 'direction', 'amount', 'purpose', 'payer', 'receiver', 'counterparty_status'], properties: [
        new OA\Property(property: 'date', description: 'Как в выписке', type: 'string', nullable: true),
        new OA\Property(property: 'doc_type', type: 'string', nullable: true),
        new OA\Property(property: 'doc_number', type: 'string', nullable: true),
        new OA\Property(property: 'direction', description: 'inflow, outflow, self-transfer; иное — не определено', type: 'string', nullable: true),
        new OA\Property(property: 'amount', type: 'string', example: '1500.00', nullable: true),
        new OA\Property(property: 'purpose', type: 'string', nullable: true),
        new OA\Property(property: 'payer', required: ['name', 'inn', 'account'], properties: [
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'inn', type: 'string', nullable: true),
            new OA\Property(property: 'account', type: 'string', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'receiver', required: ['name', 'inn', 'account'], properties: [
            new OA\Property(property: 'name', type: 'string', nullable: true),
            new OA\Property(property: 'inn', type: 'string', nullable: true),
            new OA\Property(property: 'account', type: 'string', nullable: true),
        ], type: 'object'),
        new OA\Property(property: 'counterparty_status', description: 'FOUND, WILL_CREATE, CARD_PAYMENT', type: 'string', nullable: true),
    ], type: 'object')),
    new OA\Property(property: 'total', type: 'integer'),
    new OA\Property(property: 'page', type: 'integer'),
    new OA\Property(property: 'limit', type: 'integer'),
])]
final readonly class CashBank1CImportPreviewResponse
{
    public const int LIMIT = 100;

    public function __construct(private CashImportSessionState $state, private string $previewId, private int $page)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $payload = $this->state->payload;
        $rows = is_array($payload['preview'] ?? null) ? array_values(array_filter($payload['preview'], is_array(...))) : [];
        $page = min($this->page, max(1, (int) ceil(count($rows) / self::LIMIT)));

        return [
            'preview_id' => $this->previewId,
            'file_name' => self::text($payload, 'file_name'),
            'account_name' => $this->state->account->getName(),
            'account_number' => self::text($payload, 'statement_account_display') ?? self::text($payload, 'statement_account'),
            'items' => array_map(self::item(...), array_slice($rows, ($page - 1) * self::LIMIT, self::LIMIT)),
            'total' => count($rows),
            'page' => $page,
            'limit' => self::LIMIT,
        ];
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function item(array $row): array
    {
        $amount = $row['amount'] ?? null;
        $side = static fn (string $prefix): array => ['name' => self::text($row, $prefix.'Name'), 'inn' => self::text($row, $prefix.'Inn'), 'account' => self::text($row, $prefix.'Account')];

        return [
            'date' => self::text($row, 'docDate'),
            'doc_type' => self::text($row, 'docType'),
            'doc_number' => self::text($row, 'docNumber'),
            'direction' => self::text($row, 'direction'),
            'amount' => is_int($amount) || is_float($amount) ? number_format($amount, 2, '.', '') : null,
            'purpose' => self::text($row, 'purpose'),
            'payer' => $side('payer'),
            'receiver' => $side('receiver'),
            'counterparty_status' => self::text($row, 'counterpartyStatus'),
        ];
    }

    /** @param array<array-key, mixed> $row */
    private static function text(array $row, string $key): ?string
    {
        return is_string($row[$key] ?? null) && '' !== $row[$key] ? $row[$key] : null;
    }
}
