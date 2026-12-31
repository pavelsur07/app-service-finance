<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Создание и правка статьи ДДС. Пропущенное поле — 422 (REQUIRE_ALL). Поле, закрытое для этой статьи
 * (системной или базового дерева), передаётся как null: значение в нём — отказ, а не молчаливый пропуск.
 */
#[OA\Schema(required: ['id', 'name', 'code', 'description', 'status', 'flowKind', 'sort', 'parentId', 'allowPlDocument', 'plCategoryId'])]
final readonly class CashflowCategoryFormRequest
{
    /** Контекст разбора: пропущенное поле не подменяется null. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    /**
     * @param string|null $id создание: UUIDv7, один на открытую форму (ключ повтора); правка: null
     * @param string|null $flowKind вид деятельности корневой статьи; вложенная наследует его, null — не менять
     */
    public function __construct(
        #[Assert\NotBlank(message: 'Нужен ключ повтора.', allowNull: true)]
        #[Assert\Uuid(message: 'Неверный ключ повтора.', versions: [Assert\Uuid::V7_MONOTONIC])]
        public ?string $id,
        #[Assert\NotBlank(message: 'Введите наименование.', allowNull: true, normalizer: 'trim')]
        #[Assert\Length(max: 255, maxMessage: 'Не длиннее 255 символов.')]
        public ?string $name,
        public ?string $code,
        public ?string $description,
        #[OA\Property(type: 'string', enum: ['active', 'disabled'])]
        #[Assert\Choice(choices: ['active', 'disabled'], message: 'Выберите статус.')]
        public string $status,
        #[OA\Property(type: 'string', enum: ['OPERATING', 'INVESTING', 'FINANCING'], nullable: true)]
        #[Assert\Choice(choices: ['OPERATING', 'INVESTING', 'FINANCING'], message: 'Выберите вид деятельности.')]
        public ?string $flowKind,
        #[Assert\Range(notInRangeMessage: 'Число от {{ min }} до {{ max }}.', min: -2_147_483_647, max: 2_147_483_647)]
        public ?int $sort,
        public ?string $parentId,
        public bool $allowPlDocument,
        public ?string $plCategoryId,
    ) {
    }
}
