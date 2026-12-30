<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final class ForecastDTO
{
    public string $overdueOutflow = '0.00';
    public ?string $unavailableReason = null;
    /** @var array<string, string> */
    public array $series = [];
}
