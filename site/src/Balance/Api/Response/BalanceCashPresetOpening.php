<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Начальный остаток, который не совпал или не связан. */
#[OA\Schema(required: ['name', 'cash', 'book'])]
final readonly class BalanceCashPresetOpening
{
    /**
     * @param string|null $book null — счёт не связан
     */
    public function __construct(
        public string $name,
        public string $cash,
        public ?string $book,
    ) {
    }
}
