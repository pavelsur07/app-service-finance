<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Deals\Enum\DealItemKind;
use Symfony\Component\Validator\Constraints as Assert;

final class DealItemFormData
{
    #[Assert\NotBlank(message: 'Укажите наименование.')]
    public ?string $name = null;

    #[Assert\NotNull(message: 'Выберите тип позиции.')]
    public ?DealItemKind $kind = null;

    public ?string $unit = null;

    #[Assert\NotBlank(message: 'Укажите количество.')]
    #[Assert\Positive(message: 'Количество должно быть больше нуля.')]
    public ?string $qty = null;

    #[Assert\NotBlank(message: 'Укажите цену.')]
    #[Assert\Positive(message: 'Цена должна быть больше нуля.')]
    public ?string $price = null;
}
