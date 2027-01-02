<?php

declare(strict_types=1);

namespace App\Cash\Api\Response;

final readonly class MoneyAccountSavedResponse
{
    public function __construct(public string $id, public bool $closed)
    {
    }
}
