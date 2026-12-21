<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use App\MarketplaceEconomics\Exception\InvalidEconomicsPeriodException;
use Symfony\Component\Validator\Constraints as Assert;

/** Параметры списка отметок самовыкупа: период по дате выкупа и страница. */
final class SelfBuyoutListRequest
{
    public const MAX_DAYS = 366;

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $from = '',
        #[Assert\NotBlank]
        #[Assert\Date]
        public string $to = '',
        #[Assert\Positive]
        public int $page = 1,
        #[Assert\Range(min: 1, max: 200)]
        public int $limit = 50,
    ) {
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    public function period(): array
    {
        $from = new \DateTimeImmutable($this->from);
        $to = new \DateTimeImmutable($this->to);
        if ($from > $to) {
            throw new InvalidEconomicsPeriodException('Начало периода позже конца.');
        }
        if ($from->diff($to)->days >= self::MAX_DAYS) {
            throw new InvalidEconomicsPeriodException(sprintf('Период — не больше %d дней.', self::MAX_DAYS));
        }

        return [$from, $to];
    }
}
