<?php

declare(strict_types=1);

namespace App\Cash\Application\DTO;

final readonly class MonthEvidence
{
    /**
     * @param list<array<string,mixed>> $history
     * @param list<array<string,mixed>> $occupied
     */
    public function __construct(public array $history, public array $occupied)
    {
    }
}
