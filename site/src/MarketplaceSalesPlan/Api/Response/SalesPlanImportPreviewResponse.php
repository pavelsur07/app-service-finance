<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Api\Request\ApplySalesPlanImportRequest;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanImportResult;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Предпросмотр файла плана. Списки — первые 200; `rows` и `fingerprint` остров возвращает на «Применить» как есть. */
#[OA\Schema(
    schema: 'SalesPlanImportPreviewResponse',
    required: ['file_name', 'rows_count', 'counts', 'unchanged', 'changes', 'changes_total', 'errors', 'errors_total', 'rows', 'fingerprint'],
    properties: [
        new OA\Property(property: 'file_name', type: 'string'),
        new OA\Property(property: 'rows_count', description: 'Строк с заполненными продажами', type: 'integer'),
        new OA\Property(property: 'counts', ref: new Model(type: SalesPlanChangesResponse::class)),
        new OA\Property(property: 'unchanged', type: 'integer'),
        new OA\Property(property: 'changes', type: 'array', items: new OA\Items(required: ['row', 'name', 'date', 'kind', 'old_qty', 'qty', 'amount', 'cost'], properties: [
            new OA\Property(property: 'row', type: 'integer'),
            new OA\Property(property: 'name', type: 'string'),
            new OA\Property(property: 'date', type: 'string', format: 'date'),
            new OA\Property(property: 'kind', type: 'string', enum: ['new', 'changed', 'deleted']),
            new OA\Property(property: 'old_qty', type: 'integer', nullable: true),
            new OA\Property(property: 'qty', type: 'integer'),
            new OA\Property(property: 'amount', description: 'Продажи дня, ₽', type: 'string'),
            new OA\Property(property: 'cost', description: 'Себестоимость дня, ₽', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'changes_total', type: 'integer'),
        new OA\Property(property: 'errors', description: 'Строки, которые не применятся', type: 'array', items: new OA\Items(required: ['row', 'message'], properties: [
            new OA\Property(property: 'row', type: 'integer'),
            new OA\Property(property: 'message', type: 'string'),
        ], type: 'object')),
        new OA\Property(property: 'errors_total', type: 'integer'),
        new OA\Property(property: 'rows', description: 'Строки файла для «Применить»', type: 'string'),
        new OA\Property(property: 'fingerprint', type: 'string'),
    ],
)]
final readonly class SalesPlanImportPreviewResponse
{
    private const int SHOWN = 200;

    /**
     * @param list<SalesPlanFileRow> $rows
     */
    public function __construct(
        private string $fileName,
        private array $rows,
        private SalesPlanImportResult $result,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'file_name' => $this->fileName,
            'rows_count' => \count($this->rows),
            'counts' => (new SalesPlanChangesResponse($this->result))->toArray(),
            'unchanged' => $this->result->unchanged,
            'changes' => array_map(static fn (array $change): array => [
                'row' => $change['row'],
                'name' => $change['name'],
                'date' => $change['date'],
                'kind' => $change['kind'],
                'old_qty' => $change['oldQty'],
                'qty' => $change['qty'],
                'amount' => SalesPlanFiguresResponse::rubles($change['amountMinor']),
                'cost' => SalesPlanFiguresResponse::rubles($change['costMinor']),
            ], \array_slice($this->result->changes, 0, self::SHOWN)),
            'changes_total' => \count($this->result->changes),
            'errors' => \array_slice($this->result->errors, 0, self::SHOWN),
            'errors_total' => \count($this->result->errors),
            'rows' => ApplySalesPlanImportRequest::encode($this->rows),
            'fingerprint' => $this->result->fingerprint,
        ];
    }
}
