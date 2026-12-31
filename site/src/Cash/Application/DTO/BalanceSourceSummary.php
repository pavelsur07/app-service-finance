<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class BalanceSourceSummary
{
    public function __construct(public string $date, public ?string $transaction, public string $amount, public string $currency, public ?string $description = null)
    {
    }
}
