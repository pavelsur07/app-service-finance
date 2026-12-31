<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Строка рассчитанной проводки. */
#[OA\Schema(required: ['account', 'direction', 'amount'])]
final readonly class BalanceCashLine
{
    public function __construct(
        public string $account,
        #[OA\Property(type: 'string', enum: ['increase', 'decrease'])]
        public string $direction,
        public string $amount,
    ) {
    }
}
