<?php

declare(strict_types=1);

namespace App\Cash\Api\Request;

use App\Cash\Enum\Transaction\CashDirection;
use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Создание и правка операции ДДС. Имена свойств — имена полей CashTransactionType: под ними же
 * приходят ошибки в fields. Остальные проверки — в самой форме.
 */
#[OA\Schema(
    schema: 'CashTransactionFormRequest',
    required: ['occurred_at', 'money_account_id', 'direction', 'amount', 'cashflow_category_id', 'project_direction_id', 'responsibility_center_id', 'counterparty_id', 'description'],
    properties: [
        new OA\Property(property: 'idempotency_key', description: 'Только создание, обязателен: UUIDv7, он же ID операции', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'occurred_at', type: 'string', format: 'date'),
        new OA\Property(property: 'money_account_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'direction', type: 'string', enum: ['INFLOW', 'OUTFLOW']),
        new OA\Property(property: 'amount', description: 'Больше нуля, до двух знаков; пробелы и запятая допустимы', type: 'string', example: '1500.00'),
        new OA\Property(property: 'cashflow_category_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'project_direction_id', description: 'Правка: null оставляет прежний', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'responsibility_center_id', description: 'Правка: null оставляет прежний', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'counterparty_id', type: 'string', format: 'uuid', nullable: true),
        new OA\Property(property: 'description', type: 'string', nullable: true),
    ],
)]
final readonly class CashTransactionFormRequest
{
    public function __construct(
        #[SerializedName('occurred_at')]
        #[Assert\NotBlank(message: 'Укажите дату.')]
        public ?string $occurredAt = null,
        #[SerializedName('money_account_id')]
        #[Assert\NotBlank(message: 'Выберите счёт.')]
        public ?string $moneyAccount = null,
        #[Assert\NotBlank(message: 'Выберите направление.')]
        #[Assert\Choice(choices: ['INFLOW', 'OUTFLOW'], message: 'Выберите направление.')]
        public ?string $direction = null,
        public ?string $amount = null,
        #[SerializedName('cashflow_category_id')]
        public ?string $cashflowCategory = null,
        #[SerializedName('project_direction_id')]
        public ?string $projectDirection = null,
        #[SerializedName('responsibility_center_id')]
        public ?string $responsibilityCenterId = null,
        #[SerializedName('counterparty_id')]
        public ?string $counterpartyId = null,
        public ?string $description = null,
        #[SerializedName('idempotency_key')]
        public ?string $idempotencyKey = null,
    ) {
    }

    /** @return array<string, string|null> данные для submit() формы CashTransactionType */
    public function formData(): array
    {
        return [
            'occurredAt' => $this->occurredAt,
            'moneyAccount' => $this->moneyAccount,
            // Значения вариантов ChoiceType с enum — их номера.
            'direction' => CashDirection::INFLOW->value === $this->direction ? '0' : '1',
            'amount' => $this->amount,
            'cashflowCategory' => $this->cashflowCategory,
            'projectDirection' => $this->projectDirection,
            'responsibilityCenterId' => $this->responsibilityCenterId,
            'counterpartyId' => $this->counterpartyId,
            'description' => $this->description,
        ];
    }
}
