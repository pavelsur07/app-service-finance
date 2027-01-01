<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashTransactionCreateFromRequest', properties: [
    new OA\Property(property: 'confirmed', description: 'Пользователь подтвердил создание без полного маппинга статей ОПиУ', type: 'boolean', default: false),
    new OA\Property(property: 'expenseMonth', description: 'Месяц расхода YYYY-MM. Документ получит последний день месяца, для месяца оплаты и без значения — день оплаты', type: 'string', nullable: true, pattern: '^\d{4}-(0[1-9]|1[0-2])$', example: '2026-12'),
])]
final readonly class CashTransactionCreateFromRequest
{
    public function __construct(
        public bool $confirmed = false,
        #[Assert\NotBlank(message: 'Укажите месяц расхода.', allowNull: true)]
        #[Assert\Regex(pattern: '/^\d{4}-(0[1-9]|1[0-2])$/D', message: 'Укажите месяц расхода.')]
        public ?string $expenseMonth = null,
    ) {
    }
}
