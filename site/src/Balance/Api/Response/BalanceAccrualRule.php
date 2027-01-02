<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

use OpenApi\Attributes as OA;

/** Счёт расчётов площадки или статьи ОПиУ. */
#[OA\Schema(required: ['key', 'kind', 'name', 'accountId', 'suggested'])]
final readonly class BalanceAccrualRule
{
    /**
     * @param string $key ключ для сохранения правил
     * @param string|null $accountId null — документы с этой статьёй ждут разбора
     * @param string|null $suggested счёт из шаблона профиля, пока правило не задано
     */
    public function __construct(
        public string $key,
        #[OA\Property(type: 'string', enum: ['source', 'category'])]
        public string $kind,
        public string $name,
        public ?string $accountId,
        public ?string $suggested,
    ) {
    }
}
