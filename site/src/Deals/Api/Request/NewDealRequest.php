<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class NewDealRequest extends UpdateDealRequest
{
    public function __construct(
        #[Assert\NotBlank, Assert\Uuid] public string $requestId = '',
        #[Assert\Valid] public ?TermsRequest $terms = null,
        ?string $recognizedAt = null, ?string $type = null, ?string $channel = null, ?string $title = null, ?string $counterpartyId = null,
    ) {
        parent::__construct($recognizedAt, $type, $channel, $title, $counterpartyId);
    }
}
