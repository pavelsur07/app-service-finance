<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Счёт расчётов, которому шаблон просит разрешить отрицательный остаток. */
#[OA\Schema(required: ['id', 'name'])]
final readonly class BalanceCashPresetNegative
{
    public function __construct(
        public string $id,
        public string $name,
    ) {
    }
}
