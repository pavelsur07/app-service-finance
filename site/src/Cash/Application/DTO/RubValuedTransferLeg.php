<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

/**
 * Нога кросс-валютного перевода в иностранной валюте и рублёвая сумма его парной ноги —
 * фактический курс сделки для пересчёта отчётов в рубли. Суммы — decimal string, положительные.
 */
final readonly class RubValuedTransferLeg
{
    public function __construct(
        public string $transactionId,
        public string $amount,
        public string $rubAmount,
        public ?string $accountId = null,
        public ?string $date = null,
        public ?string $direction = null,
    ) {
    }
}
