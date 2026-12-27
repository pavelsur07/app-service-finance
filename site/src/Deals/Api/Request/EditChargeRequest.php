<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use Symfony\Component\Validator\Constraints as Assert;

/** Строка полного списка расходов при правке сделки. */
final readonly class EditChargeRequest
{
    private const STALE = 'Страница устарела. Обновите её и попробуйте ещё раз.';

    public function __construct(
        /** UUID создаваемой записи: повтор запроса с ним возвращает уже созданное. */
        #[Assert\NotBlank(message: self::STALE)]
        #[Assert\Uuid(message: self::STALE)]
        public ?string $id = null,
        #[Assert\NotBlank(message: 'Выберите тип расходов.')]
        #[Assert\Uuid(message: 'Выберите тип расходов из списка.')]
        public ?string $chargeTypeId = null,
        #[Assert\NotBlank(message: 'Укажите дату признания.')]
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public ?string $recognizedAt = null,
        #[Assert\NotBlank(message: 'Укажите сумму.')]
        #[Assert\Regex('/^\d{1,12}(\.\d{1,2})?$/D', message: 'Сумма — число до 12 цифр, не больше двух знаков после запятой.')]
        #[Assert\Positive(message: 'Сумма должна быть больше нуля.')]
        public ?string $amount = null,
        #[Assert\Length(max: 255, maxMessage: 'Комментарий — не длиннее {{ limit }} символов.')]
        public ?string $comment = null,
        #[Assert\Regex('/^\d{1,12}([.]\d{1,2})?$/D'), Assert\NotBlank(allowNull: true)]
        public ?string $inputVat = null,
        #[Assert\Uuid, Assert\NotBlank(allowNull: true)] public ?string $expenseCategoryId = null,
    ) {
    }
}
