<?php

declare(strict_types=1);

namespace App\Finance\Api\Response;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['currency', 'amount', 'rate'])]
final readonly class DocumentJournalForeign
{
    public function __construct(
        public string $currency,
        public string $amount,
        public ?string $rate,
    ) {
    }
}
