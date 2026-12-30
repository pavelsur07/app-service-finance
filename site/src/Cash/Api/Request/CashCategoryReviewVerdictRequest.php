<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Application\DTO\CashCategoryReviewGroup;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(schema: 'CashCategoryReviewVerdictRequest', required: ['month', 'operations', 'category_id'], properties: [
    new OA\Property(property: 'month', type: 'string', example: '2026-11'),
    new OA\Property(property: 'operations', type: 'array', items: new OA\Items(required: ['id', 'version'], properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'version', description: 'Версия с экрана', type: 'string'),
    ], type: 'object'), maxItems: 50, minItems: 1),
    new OA\Property(property: 'category_id', description: 'null — «Верно», статья — «Исправить»', type: 'string', format: 'uuid', nullable: true),
])]
final readonly class CashCategoryReviewVerdictRequest
{
    /** Пропущенная статья — ошибка, а не «Верно». */
    public const REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    /** @param list<array<string, mixed>> $operations */
    public function __construct(
        public string $month,
        #[Assert\Count(min: 1, max: CashCategoryReviewGroup::MAX_OPERATIONS)]
        #[Assert\All([new Assert\Collection(['id' => [new Assert\NotBlank(), new Assert\Uuid(strict: false)], 'version' => new Assert\Type('string')])])]
        public array $operations,
        #[Assert\Uuid(message: 'Выберите статью из списка.', strict: false)]
        #[SerializedName('category_id')]
        public ?string $categoryId,
    ) {
    }

    /** @return array<string, string> версия с экрана по ID операции */
    public function seen(): array
    {
        $seen = [];
        foreach ($this->operations as $operation) {
            if (\is_string($operation['id']) && \is_string($operation['version'])) {
                $seen[strtolower($operation['id'])] = $operation['version'];
            }
        }

        return $seen;
    }
}
