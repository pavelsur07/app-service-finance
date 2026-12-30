<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Создание и правка перевода. Имена свойств — имена полей CashTransferType: под ними же приходят ошибки
 * в fields. Поле без значения передаётся как null: пропущенное поле — 422 (REQUIRE_ALL).
 */
#[OA\Schema(
    schema: 'CashTransferFormRequest',
    required: ['occurred_at', 'source_account_id', 'source_amount', 'target_account_id', 'target_amount', 'description', 'idempotency_key', 'version'],
    properties: [
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date', nullable: false),
        new OA\Property(property: 'source_account_id', type: 'string', format: 'uuid', nullable: false),
        new OA\Property(property: 'source_amount', description: 'Больше нуля, до двух знаков', type: 'string', example: '9500.25', nullable: false),
        new OA\Property(property: 'target_account_id', type: 'string', format: 'uuid', nullable: false),
        new OA\Property(property: 'target_amount', description: 'В одной валюте равна сумме списания', type: 'string', example: '100.00', nullable: false),
        new OA\Property(property: 'description', type: 'string', maxLength: 1024, nullable: true),
        new OA\Property(property: 'idempotency_key', description: 'Создание: обязательный UUIDv7, один на открытую форму; правка: null', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'version', description: 'Правка: обязательная версия из карточки; создание: null', type: 'string', nullable: true),
    ],
)]
final readonly class CashTransferFormRequest
{
    /** Контекст разбора: пропущенное поле не подменяется null. */
    public const array REQUIRE_ALL = [AbstractNormalizer::REQUIRE_ALL_PROPERTIES => true];

    public function __construct(
        #[SerializedName('occurred_at')]
        public ?string $occurredAt,
        #[SerializedName('source_account_id')]
        public ?string $sourceAccount,
        #[SerializedName('source_amount')]
        public ?string $sourceAmount,
        #[SerializedName('target_account_id')]
        public ?string $targetAccount,
        #[SerializedName('target_amount')]
        public ?string $targetAmount,
        public ?string $description,
        #[SerializedName('idempotency_key')]
        #[Assert\NotBlank(allowNull: true, message: 'Неверный ключ повтора.')]
        #[Assert\Uuid(message: 'Неверный ключ повтора.', versions: [Assert\Uuid::V7_MONOTONIC])]
        public ?string $idempotencyKey,
        public ?string $version,
    ) {
    }

    /** @return array<string, string|null> данные для submit() формы CashTransferType */
    public function formData(): array
    {
        return [
            'occurredAt' => $this->occurredAt,
            'sourceAccount' => $this->sourceAccount,
            'sourceAmount' => $this->sourceAmount,
            'targetAccount' => $this->targetAccount,
            'targetAmount' => $this->targetAmount,
            'description' => $this->description,
        ];
    }
}
