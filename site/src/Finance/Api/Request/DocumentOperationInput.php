<?php

declare(strict_types=1);

namespace App\Finance\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/** Строка документа ОПиУ. `id` — сохранённая операция, null — новая. */
#[OA\Schema(
    schema: 'DocumentOperationInput',
    required: ['id', 'categoryId', 'amount', 'projectDirectionId', 'responsibilityCenterId', 'comment'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'categoryId', description: 'Без статьи операция не входит в ОПиУ', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'amount', description: 'До двух знаков, может быть отрицательной', type: 'string', example: '1500.00', nullable: true),
        new OA\Property(property: 'projectDirectionId', description: 'null — проект шапки', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'responsibilityCenterId', description: 'null — ЦФО шапки', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'comment', type: 'string', maxLength: 255, nullable: true),
    ],
)]
final readonly class DocumentOperationInput
{
    public function __construct(
        public ?string $id,
        public ?string $categoryId,
        #[Assert\NotBlank(message: 'Введите сумму')]
        // Колонка — NUMERIC(15,2): больше 13 знаков до запятой не сохранить.
        #[Assert\Regex(pattern: '/^-?\d{1,13}(\.\d{1,2})?$/', message: 'Введите число, например 1 250,00')]
        public ?string $amount,
        public ?string $projectDirectionId,
        public ?string $responsibilityCenterId,
        public ?string $comment,
    ) {
    }
}
