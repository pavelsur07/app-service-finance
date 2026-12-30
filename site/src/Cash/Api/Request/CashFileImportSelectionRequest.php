<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashFileImportSelectionRequest', required: ['plan_id', 'visible', 'selected', 'operation'], properties: [
    new OA\Property(property: 'plan_id', description: 'План с экрана', type: 'string'),
    new OA\Property(property: 'visible', description: 'Строки с флажками на экране', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'selected', description: 'Из них отмеченные', type: 'array', items: new OA\Items(type: 'string')),
    new OA\Property(property: 'operation', description: 'page — отметки экрана, all — все доступные обновления файла, none — снять всё', type: 'string', enum: ['page', 'all', 'none']),
])]
final readonly class CashFileImportSelectionRequest
{
    /**
     * @param list<string> $visible
     * @param list<string> $selected
     */
    public function __construct(
        #[SerializedName('plan_id')]
        #[Assert\NotBlank]
        public string $planId,
        #[Assert\All([new Assert\Type('string')])]
        public array $visible,
        #[Assert\All([new Assert\Type('string')])]
        public array $selected,
        #[Assert\Choice(choices: ['page', 'all', 'none'])]
        public string $operation,
    ) {
    }
}
