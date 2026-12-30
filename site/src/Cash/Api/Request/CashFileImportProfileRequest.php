<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashFileImportProfileRequest', required: ['name', 'mapping'], properties: [
    new OA\Property(property: 'name', type: 'string', maxLength: 255),
    new OA\Property(property: 'mapping', ref: new Model(type: CashFileImportMapping::class)),
])]
final readonly class CashFileImportProfileRequest
{
    /** @param array<string, mixed> $mapping */
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите название профиля.', normalizer: 'trim')]
        #[Assert\Length(max: 255, maxMessage: 'Не длиннее {{ limit }} символов.')]
        public string $name,
        public array $mapping,
    ) {
    }
}
