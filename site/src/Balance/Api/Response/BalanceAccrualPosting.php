<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Что стало с документом ОПиУ в Балансе. */
#[OA\Schema(required: ['document', 'waiting', 'failure'])]
final readonly class BalanceAccrualPosting
{
    /**
     * @param BalanceJournalLink|null $document документ Баланса
     * @param bool $waiting ждёт обработки или своей даты
     * @param string|null $failure почему документ не проведён
     */
    public function __construct(
        public ?BalanceJournalLink $document,
        public bool $waiting,
        public ?string $failure,
    ) {
    }
}
