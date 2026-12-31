<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Обмен валют или перевод через границу учёта: проводится вручную. */
#[OA\Schema(required: ['id', 'reference', 'date', 'amount'])]
final readonly class BalanceCashExchange
{
    /**
     * @param string $reference точное основание
     */
    public function __construct(
        public string $id,
        public string $reference,
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        public string $amount,
    ) {
    }
}
