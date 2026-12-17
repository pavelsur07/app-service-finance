<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final class ForecastDTO
{
    public ?string $openingBalance = null;
    public ?string $closingForecast = null;
    public ?bool $hasGap = null;
    public ?string $unavailableReason = null;
    /** @var array<string, string> */
    public array $series = [];
}
