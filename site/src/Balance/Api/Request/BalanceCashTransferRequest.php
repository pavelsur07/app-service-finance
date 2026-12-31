<?php

declare(strict_types=1);

namespace App\Balance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Передача операций на проведение. */
#[OA\Schema(required: ['date', 'digest'])]
final readonly class BalanceCashTransferRequest
{
    /**
     * @param string $date та же дата, что в сверке
     * @param string $digest из сверки
     */
    public function __construct(
        #[Assert\Date(message: 'Проверьте дату.')]
        #[OA\Property(type: 'string', format: 'date')]
        public string $date,
        #[Assert\NotBlank(message: 'Повторите расчёт.')]
        public string $digest,
    ) {
    }
}
