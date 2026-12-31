<?php

declare(strict_types=1);

namespace App\Finance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(required: ['map'])]
final readonly class PLTemplateMappingRequest
{
    /** @param array<string, string> $map код статьи шаблона → id статьи компании; несопоставленных в списке нет */
    public function __construct(
        #[OA\Property(type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string', format: 'uuid'))]
        #[Assert\Count(min: 1, minMessage: 'Не выбрано ни одной статьи.')]
        #[Assert\All([new Assert\Type('string'), new Assert\NotBlank()])]
        public array $map,
    ) {
    }
}
