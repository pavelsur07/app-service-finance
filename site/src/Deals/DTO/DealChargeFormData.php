<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Deals\Entity\ChargeType;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final class DealChargeFormData
{
    /** Ключ повтора и ID создаваемой записи: выдаётся при показе формы. */
    #[Assert\NotBlank(message: 'Страница устарела. Обновите её и попробуйте ещё раз.')]
    #[Assert\Uuid(message: 'Страница устарела. Обновите её и попробуйте ещё раз.')]
    public ?string $requestId;

    #[Assert\NotNull(message: 'Выберите тип расходов.')]
    public ?ChargeType $chargeType = null;

    #[Assert\NotNull(message: 'Укажите дату признания.')]
    public ?\DateTimeImmutable $recognizedAt;

    #[Assert\NotBlank(message: 'Укажите сумму.')]
    #[Assert\Positive(message: 'Сумма должна быть больше нуля.')]
    public ?string $amount = '0';

    #[Assert\Length(max: 255, maxMessage: 'Комментарий — не длиннее {{ limit }} символов.')]
    public ?string $comment = null;

    public function __construct()
    {
        $this->requestId = Uuid::uuid7()->toString();
        $this->recognizedAt = new \DateTimeImmutable();
    }
}
