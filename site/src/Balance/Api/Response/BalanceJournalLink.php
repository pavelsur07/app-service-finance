<?php

declare(strict_types=1);

namespace App\Balance\Api\Response;

/** Связанный документ. */
final readonly class BalanceJournalLink
{
    public function __construct(public string $id, public string $number)
    {
    }
}
