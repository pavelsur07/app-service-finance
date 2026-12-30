<?php

declare(strict_types=1);

namespace App\Finance\Api\Request;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Создание и правка документа ОПиУ. Остальные проверки — в форме DocumentType. Поле без значения передаётся как null:
 * пропущенное поле — 422 (REQUIRE_ALL), иначе неполная правка молча сняла бы контрагента или удалила операции.
 */
#[OA\Schema(
    schema: 'DocumentFormRequest',
    required: ['date', 'number', 'type', 'counterpartyId', 'projectDirectionId', 'responsibilityCenterId', 'description', 'operations'],
    properties: [
        new OA\Property(property: 'date', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'number', type: 'string', maxLength: 255, nullable: true),
        new OA\Property(property: 'type', description: 'Значение из types вариантов формы', type: 'string', nullable: true),
        new OA\Property(property: 'counterpartyId', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'projectDirectionId', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'responsibilityCenterId', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'description', type: 'string', nullable: true),
        new OA\Property(property: 'operations', description: 'Все операции документа: сохранённая, которой нет в списке, удаляется', type: 'array', items: new OA\Items(ref: new Model(type: DocumentOperationInput::class))),
        new OA\Property(property: 'idempotencyKey', description: 'Только создание, обязателен: UUIDv7, он же ID документа', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'sourceId', description: 'Только создание: документ, с которого снята копия', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'version', description: 'Только правка, обязательна: version карточки', type: 'string', nullable: true),
    ],
)]
final readonly class DocumentFormRequest
{
    /** Контекст разбора: пропущенное поле не подменяется null. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    /** @param list<DocumentOperationInput> $operations */
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите дату документа.')]
        #[Assert\Date(message: 'Укажите дату документа.')]
        public ?string $date,
        #[Assert\Length(max: 255, maxMessage: 'Номер не длиннее 255 символов.')]
        public ?string $number,
        #[Assert\NotBlank(message: 'Выберите тип документа.')]
        public ?string $type,
        public ?string $counterpartyId,
        public ?string $projectDirectionId,
        public ?string $responsibilityCenterId,
        public ?string $description,
        #[Assert\Valid]
        public array $operations,
        #[Assert\NotBlank(allowNull: true, message: 'Неверный ключ повтора.')]
        #[Assert\Uuid(message: 'Неверный ключ повтора.', versions: [Assert\Uuid::V7_MONOTONIC])]
        public ?string $idempotencyKey = null,
        #[Assert\NotBlank(allowNull: true, message: 'Неверный исходный документ.')]
        #[Assert\Uuid(message: 'Неверный исходный документ.')]
        public ?string $sourceId = null,
        public ?string $version = null,
    ) {
    }
}
