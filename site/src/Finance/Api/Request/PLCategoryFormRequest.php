<?php

declare(strict_types=1);

namespace App\Finance\Api\Request;

use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLExpenseType;
use App\Finance\Enum\PLFlow;
use App\Finance\Enum\PLValueFormat;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Создание и правка статьи ОПиУ; имена полей — как в PLCategoryFormType и в `fields` расчёта влияния.
 * Поле без значения передаётся как null: пропущенное поле — 422 (REQUIRE_ALL).
 */
#[OA\Schema(required: ['id', 'name', 'code', 'parent', 'sortOrder', 'type', 'flow', 'expenseType', 'format', 'weightInParent', 'formula', 'calcOrder'])]
final readonly class PLCategoryFormRequest
{
    /** Контекст разбора: пропущенное поле не подменяется null. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    private const int MAX_INT = 2_147_483_647;

    /**
     * @param string|null $id создание: UUIDv7, один на открытую форму (ключ повтора); правка: null
     * @param int|null $sortOrder только правка: новая статья встаёт последней среди соседних
     * @param string $weightInParent множитель в итоге родителя, до 4 знаков после точки
     */
    public function __construct(
        #[Assert\NotBlank(message: 'Нужен ключ повтора.', allowNull: true)]
        #[Assert\Uuid(message: 'Неверный ключ повтора.', versions: [Assert\Uuid::V7_MONOTONIC])]
        public ?string $id,
        #[Assert\NotBlank(message: 'Введите наименование.', normalizer: 'trim')]
        #[Assert\Length(max: 255, maxMessage: 'Не длиннее 255 символов.')]
        public string $name,
        public ?string $code,
        #[OA\Property(description: 'id родителя, null — корневая статья', type: 'string', format: 'uuid', nullable: true)]
        public ?string $parent,
        #[Assert\Range(notInRangeMessage: 'Число от {{ min }} до {{ max }}.', min: -self::MAX_INT, max: self::MAX_INT)]
        public ?int $sortOrder,
        #[OA\Property(type: 'string', enum: PLCategoryType::class)]
        #[Assert\Choice(callback: [self::class, 'types'], message: 'Выберите тип строки.')]
        public string $type,
        #[OA\Property(type: 'string', enum: PLFlow::class)]
        #[Assert\Choice(callback: [self::class, 'flows'], message: 'Выберите движение.')]
        public string $flow,
        #[OA\Property(type: 'string', enum: PLExpenseType::class)]
        #[Assert\Choice(callback: [self::class, 'expenseTypes'], message: 'Выберите тип расхода.')]
        public string $expenseType,
        #[OA\Property(type: 'string', enum: PLValueFormat::class)]
        #[Assert\Choice(callback: [self::class, 'formats'], message: 'Выберите формат.')]
        public string $format,
        #[Assert\Regex(pattern: '/^-?\d{1,6}(\.\d{1,4})?$/D', message: 'Введите число меньше миллиона, до 4 знаков после точки.')]
        #[Assert\NotBlank(message: 'Введите вес.')]
        public string $weightInParent,
        public ?string $formula,
        #[Assert\Range(notInRangeMessage: 'Число от {{ min }} до {{ max }}.', min: -self::MAX_INT, max: self::MAX_INT)]
        public ?int $calcOrder,
    ) {
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_column(PLCategoryType::cases(), 'value');
    }

    /** @return list<string> */
    public static function flows(): array
    {
        return array_column(PLFlow::cases(), 'value');
    }

    /** @return list<string> */
    public static function expenseTypes(): array
    {
        return array_column(PLExpenseType::cases(), 'value');
    }

    /** @return list<string> */
    public static function formats(): array
    {
        return array_column(PLValueFormat::cases(), 'value');
    }
}
