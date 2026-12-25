<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use App\Deals\Enum\DealChannel;
use App\Deals\Enum\DealType;
use App\Deals\Service\Request\UpdateDealHeaderRequest;
use Symfony\Component\Validator\Constraints as Assert;

/** Шапка черновика (PUT /api/deals/{id}); номер сделки не меняется. */
final readonly class UpdateDealRequest
{
    public function __construct(
        #[Assert\NotBlank(message: 'Укажите дату признания.')]
        #[Assert\Date(message: 'Укажите корректную дату.')]
        public ?string $recognizedAt = null,
        #[Assert\NotBlank(message: 'Выберите тип сделки.')]
        #[Assert\Choice(callback: [self::class, 'types'], message: 'Выберите тип сделки из списка.')]
        public ?string $type = null,
        #[Assert\NotBlank(message: 'Выберите канал.')]
        #[Assert\Choice(callback: [self::class, 'channels'], message: 'Выберите канал из списка.')]
        public ?string $channel = null,
        #[Assert\Length(max: 255, maxMessage: 'Название — не длиннее {{ limit }} символов.')]
        public ?string $title = null,
        #[Assert\Uuid(message: 'Выберите контрагента из списка.')]
        public ?string $counterpartyId = null,
    ) {
    }

    /** @return list<string> */
    public static function types(): array
    {
        return array_column(DealType::cases(), 'value');
    }

    /** @return list<string> */
    public static function channels(): array
    {
        return array_column(DealChannel::cases(), 'value');
    }

    public function toCommand(): UpdateDealHeaderRequest
    {
        return new UpdateDealHeaderRequest(
            type: DealType::from((string) $this->type),
            channel: DealChannel::from((string) $this->channel),
            recognizedAt: new \DateTimeImmutable((string) $this->recognizedAt),
            title: TextInput::orNull($this->title),
            counterpartyId: TextInput::orNull($this->counterpartyId),
        );
    }
}
