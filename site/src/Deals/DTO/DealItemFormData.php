<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Deals\Enum\DealItemKind;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final class DealItemFormData
{
    /** Ключ повтора и ID создаваемой записи: выдаётся при показе формы. */
    #[Assert\NotBlank(message: 'Страница устарела. Обновите её и попробуйте ещё раз.')]
    #[Assert\Uuid(message: 'Страница устарела. Обновите её и попробуйте ещё раз.')]
    public ?string $requestId;

    #[Assert\NotBlank(message: 'Укажите наименование.')]
    #[Assert\Length(max: 255, maxMessage: 'Наименование — не длиннее {{ limit }} символов.')]
    public ?string $name = null;

    #[Assert\NotNull(message: 'Выберите тип позиции.')]
    public ?DealItemKind $kind = null;

    #[Assert\Length(max: 32, maxMessage: 'Единица измерения — не длиннее {{ limit }} символов.')]
    public ?string $unit = null;

    #[Assert\NotBlank(message: 'Укажите количество.')]
    #[Assert\Positive(message: 'Количество должно быть больше нуля.')]
    public ?string $qty = null;

    #[Assert\NotBlank(message: 'Укажите цену.')]
    #[Assert\Positive(message: 'Цена должна быть больше нуля.')]
    public ?string $price = null;

    public function __construct()
    {
        $this->requestId = Uuid::uuid7()->toString();
    }
}
