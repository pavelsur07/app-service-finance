<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Application\DTO\SelfBuyoutPreviewRow;
use App\Shared\Domain\ValueObject\Money;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'SelfBuyoutPreviewRowResponse',
    required: ['row', 'article', 'date', 'listing', 'quantity', 'agent_fee', 'sale_price', 'purpose', 'error'],
    properties: [
        new OA\Property(property: 'row', description: 'Номер строки в файле', type: 'integer'),
        new OA\Property(property: 'article', description: 'Артикул как в файле', type: 'string'),
        new OA\Property(property: 'date', type: 'string', format: 'date', nullable: true),
        new OA\Property(property: 'listing', description: 'Найденный товар', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: SelfBuyoutListingResponse::class))]),
        new OA\Property(property: 'quantity', type: 'integer', nullable: true),
        new OA\Property(property: 'agent_fee', description: 'Вознаграждение агента, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'sale_price', description: 'Цена продавца за штуку, ₽; не указана — null', type: 'string', nullable: true),
        new OA\Property(property: 'purpose', description: 'Цель; не указана — null', type: 'string', enum: ['promotion', 'goods_return'], nullable: true),
        new OA\Property(property: 'error', description: 'Почему строку нельзя записать; исправная — null', type: 'string', nullable: true),
    ],
)]
final readonly class SelfBuyoutPreviewRowResponse
{
    public function __construct(private SelfBuyoutPreviewRow $row)
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'row' => $this->row->rowNumber,
            'article' => $this->row->article,
            'date' => $this->row->date,
            'listing' => null === $this->row->listing ? null : (new SelfBuyoutListingResponse($this->row->listing))->toArray(),
            'quantity' => $this->row->quantity,
            'agent_fee' => null === $this->row->agentFeeMinor ? null : Money::fromMinor($this->row->agentFeeMinor, 'RUB')->toDecimalString(),
            'sale_price' => null === $this->row->salePriceMinor ? null : Money::fromMinor($this->row->salePriceMinor, 'RUB')->toDecimalString(),
            'purpose' => $this->row->purpose?->value,
            'error' => $this->row->error,
        ];
    }
}
