<?php

declare(strict_types=1);

namespace App\Deals\Service\Request;

use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealType;

final class UpdateDealHeaderRequest
{
    public function __construct(
        public readonly DealType $type,
        public readonly DealChannel $channel,
        public readonly \DateTimeImmutable $recognizedAt,
        public readonly ?string $title = null,
        public readonly ?string $counterpartyId = null,
    ) {
    }
}
