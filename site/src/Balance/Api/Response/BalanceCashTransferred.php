<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Итог передачи. */
#[OA\Schema(required: ['queued'])]
final readonly class BalanceCashTransferred
{
    public function __construct(
        public int $queued,
    ) {
    }
}
