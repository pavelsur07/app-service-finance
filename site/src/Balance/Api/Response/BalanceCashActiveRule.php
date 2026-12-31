<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Действующее правило статьи или контрагента: что заменит новое назначение того же уровня. */
#[OA\Schema(required: ['key', 'accountId', 'operations', 'amount'])]
final readonly class BalanceCashActiveRule
{
    /** @param int $operations сколько операций сейчас идут по этому правилу */
    public function __construct(
        public string $key,
        public string $accountId,
        public int $operations,
        public string $amount,
    ) {
    }
}
