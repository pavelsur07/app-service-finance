<?php

declare(strict_types=1);

namespace App\Deals\Api\Request;

use App\Deals\Enum\DealItemKind;
use App\Deals\Service\Request\AddDealItemRequest;
use Symfony\Component\Validator\Constraints as Assert;

/** Новая позиция (POST /api/deals/{id}/items). Границы разрядов держат сумму в пределах колонки. */
final readonly class AddItemRequest
{
    private const STALE = 'Страница устарела. Обновите её и попробуйте ещё раз.';

    public function __construct(
        /** UUID создаваемой записи: повтор запроса с ним возвращает уже созданное. */
        #[Assert\NotBlank(message: self::STALE)]
        #[Assert\Uuid(message: self::STALE)]
        public ?string $requestId = null,
        #[Assert\NotBlank(message: 'Укажите наименование.', normalizer: [TextInput::class, 'clean'])]
        #[Assert\Length(max: 255, maxMessage: 'Наименование — не длиннее {{ limit }} символов.')]
        public ?string $name = null,
        #[Assert\NotBlank(message: 'Выберите вид позиции.')]
        #[Assert\Choice(callback: [self::class, 'kinds'], message: 'Выберите вид позиции из списка.')]
        public ?string $kind = null,
        #[Assert\NotBlank(message: 'Укажите количество.')]
        #[Assert\Regex('/^\d{1,7}(\.\d{1,2})?$/D', message: 'Количество — число до 7 цифр, не больше двух знаков после запятой.')]
        #[Assert\Positive(message: 'Количество должно быть больше нуля.')]
        public ?string $qty = null,
        #[Assert\NotBlank(message: 'Укажите цену.')]
        #[Assert\Regex('/^\d{1,8}(\.\d{1,2})?$/D', message: 'Цена — число до 8 цифр, не больше двух знаков после запятой.')]
        #[Assert\Positive(message: 'Цена должна быть больше нуля.')]
        public ?string $price = null,
        #[Assert\Length(max: 32, maxMessage: 'Единица измерения — не длиннее {{ limit }} символов.')]
        public ?string $unit = null,
        #[Assert\Choice(['included', 'extra', 'exempt'], message: 'Выберите способ расчёта НДС.')]
        public ?string $vatMode = null,
        #[Assert\Choice([0, 5, 7, 10, 18, 20, 22], message: 'Выберите ставку НДС.')]
        public ?int $vatRate = null,
        #[Assert\Regex('/^\d{1,12}(\.\d{1,2})?$/D', message: 'Укажите плановые затраты по строке с точностью до копейки.')]
        public ?string $plannedCost = null,
    ) {
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_column(DealItemKind::cases(), 'value');
    }

    public function toCommand(): AddDealItemRequest
    {
        return new AddDealItemRequest(
            name: TextInput::clean($this->name),
            kind: DealItemKind::from((string) $this->kind),
            qty: (string) $this->qty,
            price: (string) $this->price,
            unit: TextInput::orNull($this->unit),
            vatMode: $this->vatMode,
            vatRate: $this->vatRate,
            plannedCost: $this->plannedCost,
            id: strtolower((string) $this->requestId),
        );
    }
}
