<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['accountId', 'direction', 'amount'])]
final readonly class BalanceDocumentLineRequest
{
    public function __construct(
        #[Assert\Sequentially([new Assert\NotBlank(message: 'Выберите счёт.'), new Assert\Uuid(message: 'Выберите счёт.', strict: false)])]
        public string $accountId,
        #[Assert\Choice(choices: ['increase', 'decrease'], message: 'Укажите направление.')]
        #[OA\Property(enum: ['increase', 'decrease'])]
        public string $direction,
        #[Assert\NotBlank(message: 'Укажите сумму.')]
        #[OA\Property(description: 'Положительная десятичная сумма с точностью валюты книги', example: '1500.00')]
        public string $amount,
    ) {
    }
}
