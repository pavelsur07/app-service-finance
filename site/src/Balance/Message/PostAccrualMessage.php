<?php

declare(strict_types=1);

namespace App\Balance\Message;

final readonly class PostAccrualMessage
{
    public function __construct(public string $companyId, public string $sourceId)
    {
    }
}
