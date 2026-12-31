<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Прогноз по счёту баланса. */
#[OA\Schema(required: ['account', 'before', 'delta', 'after', 'negative'])]
final readonly class BalanceCashPresetEffect
{
    /**
     * @param bool $negative в какой-то момент возможен минус
     */
    public function __construct(
        public string $account,
        public string $before,
        public string $delta,
        public string $after,
        public bool $negative,
    ) {
    }
}
