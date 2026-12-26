<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class TermsRequest
{
    public function __construct(
        #[Assert\PositiveOrZero] public int $version,
        #[Assert\Length(max: 64)] public ?string $contractNumber = null,
        #[Assert\Date, Assert\NotBlank(allowNull: true)] public ?string $contractDate = null,
        #[Assert\Date, Assert\NotBlank(allowNull: true)] public ?string $plannedDate = null,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $managerId = null,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $projectId = null,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $centerId = null,
        #[Assert\Length(max: 1000)] public ?string $paymentTerms = null,
        #[Assert\Length(max: 2000)] public ?string $comment = null,
    ) {
    }
}
