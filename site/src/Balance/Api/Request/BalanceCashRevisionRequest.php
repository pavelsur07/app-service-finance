<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;

/** Действие над настройками указанной версии. */
#[OA\Schema(required: ['revision'])]
final readonly class BalanceCashRevisionRequest
{
    /**
     * @param int $revision версия настроек, которую видел пользователь
     */
    public function __construct(
        public int $revision,
    ) {
    }
}
