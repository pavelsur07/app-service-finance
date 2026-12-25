<?php

declare(strict_types=1);

namespace App\Deals\DTO;

use App\Company\Entity\Counterparty;
use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealType;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;

final class CreateDealFormData
{
    /** Ключ повтора и ID создаваемой записи: выдаётся при показе формы. */
    #[Assert\NotBlank(message: 'Страница устарела. Обновите её и попробуйте ещё раз.')]
    #[Assert\Uuid(message: 'Страница устарела. Обновите её и попробуйте ещё раз.')]
    public ?string $requestId;

    #[Assert\NotNull(message: 'Укажите дату признания.')]
    public ?\DateTimeImmutable $recognizedAt;

    #[Assert\Length(max: 255, maxMessage: 'Название — не длиннее {{ limit }} символов.')]
    public ?string $title = null;

    #[Assert\NotNull(message: 'Выберите тип сделки.')]
    #[Assert\Choice(callback: [DealType::class, 'cases'], message: 'Выберите тип сделки.')]
    public ?DealType $type = null;

    #[Assert\NotNull(message: 'Выберите канал.')]
    #[Assert\Choice(callback: [DealChannel::class, 'cases'], message: 'Выберите канал.')]
    public ?DealChannel $channel = null;

    public ?Counterparty $counterpartyId = null;

    public function __construct()
    {
        $this->requestId = Uuid::uuid7()->toString();
        $this->recognizedAt = new \DateTimeImmutable();
    }
}
