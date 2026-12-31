<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Счёт документа в списке. */
final readonly class BalanceJournalAccount
{
    public function __construct(
        public string $name,
        #[OA\Property(type: 'string', enum: ['increase', 'decrease'])]
        public string $direction,
    ) {
    }
}
