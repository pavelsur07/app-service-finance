<?php

declare(strict_types=1);

namespace App\Company\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['id', 'name'])]
final readonly class CreateProjectRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid(versions: [Assert\Uuid::V7_MONOTONIC])]
        public string $id,
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 255)]
        #[Assert\Regex(pattern: '/\x00/', match: false)]
        public string $name,
        #[Assert\Uuid]
        public ?string $parentId = null,
    ) {
    }
}
