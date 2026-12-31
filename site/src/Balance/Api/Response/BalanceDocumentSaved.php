<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Итог сохранения. Отказ в проведении — не ошибка запроса: черновик сохранён, причина в `error`. */
#[OA\Schema(required: ['id', 'number', 'version', 'status', 'error'])]
final readonly class BalanceDocumentSaved
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        public string $number,
        public int $version,
        #[OA\Property(enum: ['draft', 'posted'])]
        public string $status,
        public ?string $error,
    ) {
    }
}
