<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;

/** Включить автопроведение от своего имени или остановить. */
#[OA\Schema(required: ['revision', 'enabled'])]
final readonly class BalanceCashAutomationRequest
{
    /**
     * @param int $revision версия настроек, которую видел пользователь
     */
    public function __construct(
        public int $revision,
        public bool $enabled,
    ) {
    }
}
