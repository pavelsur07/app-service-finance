<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Включить начисления с месяца или остановить. */
#[OA\Schema(required: ['revision', 'enabled', 'from'])]
final readonly class BalanceAccrualAutomationRequest
{
    /**
     * @param int $revision версия настроек, которую видел пользователь
     * @param string|null $from месяц начала YYYY-MM; при остановке не используется
     */
    public function __construct(
        public int $revision,
        public bool $enabled,
        #[Assert\Regex(pattern: '/^\d{4}-(0[1-9]|1[0-2])$/D', message: 'Выберите месяц начала.')]
        public ?string $from,
    ) {
    }

    /** Первый день месяца начала, null — остановить. */
    public function month(): ?string
    {
        return $this->enabled ? $this->from.'-01' : null;
    }
}
