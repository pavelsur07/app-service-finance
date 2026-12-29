<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Request;

use App\MarketplaceEconomics\Application\Action\SaveSelfBuyoutsAction;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutInput;
use App\MarketplaceEconomics\Domain\SelfBuyoutPurpose;
use App\Shared\Domain\ValueObject\Money;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Пакет отметок самовыкупа: значение заменяет прежнее для товара, дня, цены продажи и цели. Вознаграждение агента — рубли
 * строкой за все штуки отметки; товар по умолчанию вернулся на склад.
 */
final class SaveSelfBuyoutsRequest
{
    /**
     * @param list<array{listing_id: string, date: string, quantity: int, agent_fee?: string, goods_returned?: bool, sale_price?: string|null, id?: string|null, purpose?: string|null}> $items
     */
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(required: ['listing_id', 'date', 'quantity'], properties: [
            new OA\Property(property: 'listing_id', type: 'string', format: 'uuid'),
            new OA\Property(property: 'date', type: 'string', format: 'date'),
            new OA\Property(property: 'quantity', type: 'integer', maximum: SelfBuyoutInput::MAX_QUANTITY, minimum: 1),
            new OA\Property(property: 'agent_fee', description: 'Вознаграждение агента за все штуки, ₽', type: 'string', example: '1500.00'),
            new OA\Property(property: 'goods_returned', description: 'Товар вернулся на склад (по умолчанию да)', type: 'boolean'),
            new OA\Property(property: 'sale_price', description: 'Цена продавца за штуку, ₽; не указана — средняя цена дня', type: 'string', nullable: true, example: '390.00'),
            new OA\Property(property: 'id', description: 'Изменяемая отметка: без него новая цена заводит отдельную отметку', type: 'string', format: 'uuid', nullable: true),
            new OA\Property(property: 'purpose', description: 'Цель: продвижение или возврат товара; не указана — у существующей отметки прежняя, у новой — продвижение', type: 'string', enum: ['promotion', 'goods_return'], nullable: true),
        ]))]
        #[Assert\Count(min: 1, max: SaveSelfBuyoutsAction::MAX_BATCH)]
        #[Assert\All([new Assert\NotNull(), new Assert\Type('array'), new Assert\Collection(fields: [
            'listing_id' => [new Assert\NotBlank(), new Assert\Uuid()],
            'date' => [new Assert\NotBlank(), new Assert\Type('string'), new Assert\Date()],
            'quantity' => [new Assert\NotNull(), new Assert\Type('int'), new Assert\Range(min: 1, max: SelfBuyoutInput::MAX_QUANTITY)],
            'agent_fee' => new Assert\Optional([new Assert\Type('string'), new Assert\Regex(pattern: '/^\d{1,8}(\.\d{1,2})?$/', message: 'Сумма в рублях, не больше 99 999 999,99.')]),
            'goods_returned' => new Assert\Optional([new Assert\Type('bool')]),
            'sale_price' => new Assert\Optional([new Assert\Type('string'), new Assert\Regex(pattern: '/^(?!0+(\.0+)?$)\d{1,8}(\.\d{1,2})?$/D', message: 'Цена продажи — рубли больше нуля, не больше 99 999 999,99.')]),
            'id' => new Assert\Optional([new Assert\Type('string'), new Assert\Uuid()]),
            'purpose' => new Assert\Optional([new Assert\Choice(choices: ['promotion', 'goods_return'], message: 'Цель — promotion или goods_return.')]),
        ])])]
        public array $items = [],
    ) {
    }

    /** @return list<SelfBuyoutInput> */
    public function inputs(): array
    {
        return array_map(static fn (array $item): SelfBuyoutInput => new SelfBuyoutInput(
            $item['listing_id'],
            new \DateTimeImmutable($item['date']),
            $item['quantity'],
            Money::fromString($item['agent_fee'] ?? '0', 'RUB')->amountMinor(),
            $item['goods_returned'] ?? true,
            self::price($item['sale_price'] ?? null),
            '' === ($item['id'] ?? '') ? null : $item['id'],
            null === ($item['purpose'] ?? null) ? null : SelfBuyoutPurpose::from($item['purpose']),
        ), $this->items);
    }

    private static function price(?string $value): ?int
    {
        return null === $value || '' === $value ? null : Money::fromString($value, 'RUB')->amountMinor();
    }
}
