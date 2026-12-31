<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['date', 'reason', 'requestKey'])]
final readonly class BalanceReversalRequest
{
    public function __construct(
        #[Assert\Sequentially([new Assert\NotBlank(message: 'Укажите дату.'), new Assert\Date(message: 'Укажите дату.')])]
        #[OA\Property(format: 'date')]
        public string $date,
        #[Assert\NotBlank(message: 'Укажите основание.', normalizer: 'trim')]
        public string $reason,
        #[Assert\NotBlank(message: 'Укажите ключ запроса.')]
        #[OA\Property(description: 'Один на открытое окно: повтор возвращает то же сторно')]
        public string $requestKey,
    ) {
    }
}
