<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Новая версия настроек. */
#[OA\Schema(required: ['revision'])]
final readonly class BalanceCashRevision
{
    public function __construct(
        public int $revision,
    ) {
    }
}
