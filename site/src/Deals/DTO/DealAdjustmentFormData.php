<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Deals\Enum\DealAdjustmentType;
use Symfony\Component\Validator\Constraints as Assert;

final class DealAdjustmentFormData
{
    #[Assert\NotNull(message: 'Выберите тип корректировки.')]
    #[Assert\Choice(callback: [DealAdjustmentType::class, 'cases'], message: 'Выберите тип корректировки.')]
    public DealAdjustmentType $type;

    #[Assert\NotNull(message: 'Укажите дату признания.')]
    public \DateTimeImmutable $recognizedAt;

    #[Assert\Positive(message: 'Сумма должна быть больше нуля.')]
    public string $amount = '0';

    #[Assert\Length(max: 500, maxMessage: 'Комментарий — не длиннее {{ limit }} символов.')]
    public ?string $comment = null;

    public function __construct()
    {
        $this->recognizedAt = new \DateTimeImmutable();
    }
}
