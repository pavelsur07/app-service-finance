<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Api\Response;

use App\MarketplaceSalesPlan\Domain\SalesFigures;
use App\Shared\Domain\ValueObject\Money;
use OpenApi\Attributes as OA;

/** Продажи за период: суммы — рубли десятичной строкой; средние при нуле штук — `null`. */
#[OA\Schema(
    schema: 'SalesPlanFiguresResponse',
    required: ['qty', 'amount', 'average_check', 'unit_cost', 'gross_profit'],
    properties: [
        new OA\Property(property: 'qty', type: 'integer'),
        new OA\Property(property: 'amount', description: 'Продажи до СПП, ₽', type: 'string', example: '30000.50'),
        new OA\Property(property: 'average_check', description: 'Средний чек до СПП, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'unit_cost', description: 'Себестоимость единицы, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'gross_profit', description: 'Валовая прибыль: продажи − себестоимость, ₽', type: 'string'),
    ],
)]
final readonly class SalesPlanFiguresResponse
{
    public function __construct(private SalesFigures $figures)
    {
    }

    /** @return array{qty: int, amount: string, average_check: ?string, unit_cost: ?string, gross_profit: string} */
    public function toArray(): array
    {
        $check = $this->figures->averageCheckMinor();
        $cost = $this->figures->unitCostMinor();

        return [
            'qty' => $this->figures->qty,
            'amount' => self::rubles($this->figures->amountMinor),
            'average_check' => null === $check ? null : self::rubles($check),
            'unit_cost' => null === $cost ? null : self::rubles($cost),
            'gross_profit' => self::rubles($this->figures->grossProfitMinor()),
        ];
    }

    /** Копейки → рубли десятичной строкой. */
    public static function rubles(int $minor): string
    {
        return Money::fromMinor($minor, 'RUB')->toDecimalString();
    }
}
