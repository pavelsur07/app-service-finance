<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Контрагент для выбора. */
#[OA\Schema(required: ['id', 'name'])]
final readonly class BalanceCashParty
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }
}
