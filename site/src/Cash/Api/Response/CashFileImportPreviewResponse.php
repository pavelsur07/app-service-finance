<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

use App\Cash\Api\Request\CashFileImportPreviewRequest;
use App\Cash\Application\Service\Import\File\CashFileDescriptionPlan;
use OpenApi\Attributes as OA;

/**
 * @phpstan-import-type Plan from CashFileDescriptionPlan
 * @phpstan-import-type PlanRow from CashFileDescriptionPlan
 */
#[OA\Schema(schema: 'CashFileImportPreviewResponse', required: ['plan_id', 'file_name', 'summary', 'selected_count', 'items', 'total', 'page', 'limit'], properties: [
    new OA\Property(property: 'plan_id', type: 'string'),
    new OA\Property(property: 'file_name', type: 'string'),
    new OA\Property(property: 'summary', description: 'Строк файла по действиям', required: ['create', 'unchanged', 'update_description', 'conflict', 'invalid'], properties: [
        new OA\Property(property: 'create', type: 'integer'),
        new OA\Property(property: 'unchanged', type: 'integer'),
        new OA\Property(property: 'update_description', type: 'integer'),
        new OA\Property(property: 'conflict', type: 'integer'),
        new OA\Property(property: 'invalid', type: 'integer'),
    ], type: 'object'),
    new OA\Property(property: 'selected_count', description: 'Выбрано обновлений во всём файле', type: 'integer'),
    new OA\Property(property: 'items', type: 'array', items: new OA\Items(required: ['row_id', 'action', 'reason', 'selected', 'date', 'amount', 'currency', 'direction', 'doc_number', 'counterparty', 'description', 'errors', 'operation'], properties: [
        new OA\Property(property: 'row_id', type: 'string'),
        new OA\Property(property: 'action', type: 'string', enum: CashFileImportPreviewRequest::ACTIONS),
        new OA\Property(property: 'reason', type: 'string'),
        new OA\Property(property: 'selected', type: 'boolean'),
        new OA\Property(property: 'date', type: 'string', nullable: true),
        new OA\Property(property: 'amount', type: 'string', nullable: true),
        new OA\Property(property: 'currency', type: 'string'),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW'], nullable: true),
        new OA\Property(property: 'doc_number', type: 'string', nullable: true),
        new OA\Property(property: 'counterparty', type: 'string', nullable: true),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'errors', type: 'array', items: new OA\Items(type: 'string')),
        new OA\Property(property: 'operation', description: 'Найденная операция ДДС', required: ['doc_number', 'counterparty', 'description', 'import_source'], properties: [
            new OA\Property(property: 'doc_number', type: 'string', nullable: true),
            new OA\Property(property: 'counterparty', type: 'string', nullable: true),
            new OA\Property(property: 'description', type: 'string', nullable: true),
            new OA\Property(property: 'import_source', type: 'string', nullable: true),
        ], type: 'object', nullable: true),
    ], type: 'object')),
    new OA\Property(property: 'total', type: 'integer'),
    new OA\Property(property: 'page', type: 'integer'),
    new OA\Property(property: 'limit', type: 'integer'),
])]
final readonly class CashFileImportPreviewResponse
{
    public const int LIMIT = 50;

    /**
     * @param Plan $plan
     * @param array<string, mixed> $payload
     */
    public function __construct(private array $plan, private array $payload, private CashFileImportPreviewRequest $request)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $chosen = is_array($this->payload['selected_descriptions'] ?? null) ? $this->payload['selected_descriptions'] : [];
        $selected = array_fill_keys(array_filter($chosen, is_string(...)), true);
        $summary = self::summary($this->plan);
        $rows = '' === $this->request->filter ? $this->plan['rows'] : array_filter($this->plan['rows'], fn (array $row): bool => $row['action'] === $this->request->filter);
        // Страница за концом списка (сменили отбор) — последняя непустая.
        $page = min($this->request->page, max(1, (int) ceil(count($rows) / self::LIMIT)));
        $items = [];
        foreach (array_slice($rows, ($page - 1) * self::LIMIT, self::LIMIT, true) as $id => $row) {
            $items[] = self::item((string) $id, $row, isset($selected[$id]));
        }

        return [
            'plan_id' => $this->payload['description_plan'] ?? '',
            'file_name' => $this->payload['file_name'] ?? '',
            'summary' => $summary,
            'selected_count' => count($selected),
            'items' => $items,
            'total' => count($rows),
            'page' => $page,
            'limit' => self::LIMIT,
        ];
    }

    /**
     * @param Plan $plan
     *
     * @return array<string, int>
     */
    public static function summary(array $plan): array
    {
        $summary = array_fill_keys(CashFileImportPreviewRequest::ACTIONS, 0);
        foreach ($plan['rows'] as $row) {
            ++$summary[$row['action']];
        }

        return $summary;
    }

    /**
     * @param PlanRow $row
     *
     * @return array<string, mixed>
     */
    private static function item(string $id, array $row, bool $selected): array
    {
        ['input' => $input, 'snapshot' => $operation] = $row;

        return [
            'row_id' => $id,
            'action' => $row['action'],
            'reason' => $row['reason'],
            'selected' => $selected,
            'date' => '' === $input['date'] ? null : $input['date'],
            'amount' => '' === $input['amount'] ? null : $input['amount'],
            'currency' => $input['currency'],
            'direction' => '' === $input['direction'] ? null : $input['direction'],
            'doc_number' => $input['docNumber'],
            'counterparty' => $input['counterparty'],
            'description' => $input['description'],
            'errors' => $input['errors'],
            'operation' => null === $operation ? null : [
                'doc_number' => $operation['docNumber'],
                'counterparty' => $operation['counterparty'],
                'description' => $row['oldDescription'],
                'import_source' => $operation['importSource'],
            ],
        ];
    }
}
