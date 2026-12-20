<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Период отчёта «Остатки и счета» и пересчёта остатков, обе границы включительно. */
#[OA\Schema(schema: 'AccountBalancesPeriodRequest', required: ['from', 'to'], properties: [
    new OA\Property(property: 'from', type: 'string', format: 'date'),
    new OA\Property(property: 'to', type: 'string', format: 'date'),
])]
final readonly class AccountBalancesPeriodRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите дату начала.')]
        #[Assert\Date]
        public string $from = '',
        #[Assert\NotBlank(message: 'Укажите дату окончания.')]
        #[Assert\Date]
        #[Assert\GreaterThanOrEqual(propertyPath: 'from', message: 'Дата окончания раньше даты начала.')]
        public string $to = '',
    ) {
    }

    public function fromDate(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->from);
    }

    public function toDate(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->to);
    }
}
