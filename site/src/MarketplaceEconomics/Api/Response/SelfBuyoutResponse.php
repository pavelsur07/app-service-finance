<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutListing;
use App\MarketplaceEconomics\Application\DTO\SelfBuyoutRow;
use App\Shared\Domain\ValueObject\Money;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutResponse',
    required: ['id', 'date', 'listing_id', 'listing', 'quantity', 'matched_quantity', 'agent_fee', 'goods_returned', 'pending', 'day_counted', 'sale_price', 'sold_quantity', 'averaged', 'revenue', 'cost_price_unit', 'cost_price_return', 'cost_price_missing', 'purpose'],
    properties: [
        new OA\Property(property: 'id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'date', type: 'string', format: 'date'),
        new OA\Property(property: 'listing_id', type: 'string', format: 'uuid'),
        new OA\Property(property: 'listing', description: 'Товар; удалён из каталога — null', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: SelfBuyoutListingResponse::class))]),
        new OA\Property(property: 'quantity', description: 'Отмечено штук', type: 'integer'),
        new OA\Property(property: 'matched_quantity', description: 'Учтено в экономике: не больше проданных за день штук товара, с ценой — проданных по ней', type: 'integer'),
        new OA\Property(property: 'agent_fee', description: 'Вознаграждение агента за все штуки, ₽', type: 'string'),
        new OA\Property(property: 'goods_returned', description: 'Товар вернулся на склад', type: 'boolean'),
        new OA\Property(property: 'pending', description: 'Экономика дня ещё пересчитывается с этой отметкой', type: 'boolean'),
        new OA\Property(property: 'day_counted', description: 'День есть в экономике: данные маркетплейса за дату загружены', type: 'boolean'),
        new OA\Property(property: 'sale_price', description: 'Цена продавца за штуку, ₽; не указана — null', type: 'string', nullable: true),
        new OA\Property(property: 'sold_quantity', description: 'Продано штук товара за день по любой цене', type: 'integer'),
        new OA\Property(property: 'averaged', description: 'Цена не указана, а продажи дня — по разным ценам: взята средняя', type: 'boolean'),
        new OA\Property(property: 'revenue', description: 'Выручка, убранная из продаж, ₽; не учтено или день пересчитывается — null', type: 'string', nullable: true),
        new OA\Property(property: 'cost_price_unit', description: 'Себестоимость штуки на дату, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'cost_price_return', description: 'Возврат себестоимости учтённых штук, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'cost_price_missing', description: 'Штуки учтены, но себестоимость товара на дату не задана', type: 'boolean'),
        new OA\Property(property: 'purpose', description: 'Цель: продвижение или возврат товара', type: 'string', enum: ['promotion', 'goods_return']),
    ],
)]
final readonly class SelfBuyoutResponse
{
    public function __construct(private SelfBuyoutRow $row, private ?SelfBuyoutListing $listing)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->row->id,
            'date' => $this->row->date,
            'listing_id' => $this->row->listingId,
            'listing' => null === $this->listing ? null : (new SelfBuyoutListingResponse($this->listing))->toArray(),
            'quantity' => $this->row->quantity,
            'matched_quantity' => $this->row->matchedQuantity,
            'agent_fee' => Money::fromMinor($this->row->agentFeeMinor, 'RUB')->toDecimalString(),
            'goods_returned' => $this->row->goodsReturned,
            'pending' => $this->row->pending,
            'day_counted' => $this->row->counted,
            'sale_price' => null === $this->row->salePriceMinor ? null : Money::fromMinor($this->row->salePriceMinor, 'RUB')->toDecimalString(),
            'sold_quantity' => $this->row->soldQuantity,
            'averaged' => $this->row->averaged,
            'revenue' => self::rub($this->row->revenueMinor),
            'cost_price_unit' => null === $this->row->costPriceReturnMinor ? null
                : Money::fromMinor($this->row->costPriceReturnMinor, 'RUB')->multiplyByRatio('1', (string) $this->row->matchedQuantity)->toDecimalString(),
            'cost_price_return' => self::rub($this->row->costPriceReturnMinor),
            'cost_price_missing' => $this->row->costPriceMissing(),
            'purpose' => $this->row->purpose->value,
        ];
    }

    private static function rub(?int $minor): ?string
    {
        return null === $minor ? null : Money::fromMinor($minor, 'RUB')->toDecimalString();
    }
}
