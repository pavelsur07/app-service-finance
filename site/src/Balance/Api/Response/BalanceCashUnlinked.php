<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Счёт ДДС без связи со счётом баланса. */
#[OA\Schema(required: ['id', 'name', 'operations'])]
final readonly class BalanceCashUnlinked
{
    /**
     * @param int $operations операций, которые из-за этого ждут
     */
    public function __construct(
        public string $id,
        public string $name,
        public int $operations,
    ) {
    }
}
