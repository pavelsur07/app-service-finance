<?php

declare(strict_types=1);

namespace App\OneC\Api\Request;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/** Привязка банковского счёта 1С; money_account_id обязателен, null — снять привязку вместе с датой. */
#[OA\Schema(required: ['money_account_id'])]
final readonly class OneCBankLinkRequest
{
    public function __construct(
        #[SerializedName('money_account_id')]
        #[Assert\Uuid(message: 'Выберите денежный счёт из списка.')]
        public ?string $moneyAccountId,
        #[OA\Property(description: 'Операции раньше этой даты не создаются. null или пропущенное поле снимает дату. Обязательна, если на денежном счёте есть операции не из 1С.', type: 'string', format: 'date', nullable: true)]
        #[SerializedName('import_from')]
        #[Assert\NotBlank(message: 'Укажите дату начала загрузки.', allowNull: true)]
        #[Assert\Date(message: 'Укажите дату начала загрузки.')]
        public ?string $importFrom = null,
    ) {
    }
}
