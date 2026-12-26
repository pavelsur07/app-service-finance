<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'documentId', 'date', 'deletedAt', 'number', 'description', 'type', 'typeLabel', 'status', 'statusLabel', 'cashTransactionId', 'violation', 'refund', 'payrollManaged', 'dealManaged', 'project', 'responsibilityCenter', 'counterparty', 'category', 'operationCount', 'operations', 'income', 'expense', 'result', 'currency', 'foreign', 'rawAmount', 'comment'])]
final readonly class DocumentJournalRow
{
    /**
     * @param list<DocumentJournalOperation> $operations
     */
    public function __construct(
        public string $id,
        public string $documentId,
        public string $date,
        public ?string $deletedAt,
        public ?string $number,
        public ?string $description,
        public string $type,
        public string $typeLabel,
        public string $status,
        public string $statusLabel,
        public ?string $cashTransactionId,
        public bool $violation,
        public bool $refund,
        public bool $payrollManaged,
        public bool $dealManaged,
        public ?string $project,
        public ?string $responsibilityCenter,
        public ?string $counterparty,
        public ?string $category,
        public int $operationCount,
        public array $operations,
        public ?string $income,
        public ?string $expense,
        public ?string $result,
        public string $currency,
        public ?DocumentJournalForeign $foreign,
        public ?string $rawAmount,
        public ?string $comment,
    ) {
    }
}
