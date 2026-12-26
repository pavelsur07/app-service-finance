<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class EditDealRequest
{
    /** @param list<EditChargeRequest>|null $charges */
    public function __construct(
        #[Assert\Valid] public ?UpdateDealRequest $header = null,
        #[Assert\Valid] public ?TermsRequest $terms = null,
        #[Assert\Valid, Assert\All([new Assert\NotNull(), new Assert\Type(EditChargeRequest::class)])] public ?array $charges = null,
    ) {
    }
}
