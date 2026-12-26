<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class SetChargeTypeCategoryRequest
{
    public function __construct(
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $categoryId,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $previousCategoryId,
    ) {
    }
}
