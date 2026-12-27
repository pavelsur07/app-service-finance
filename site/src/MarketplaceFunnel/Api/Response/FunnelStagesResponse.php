<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Api\Response;

use App\MarketplaceFunnel\Application\DTO\FunnelReportRow;
use App\Shared\Domain\ValueObject\Money;
use OpenApi\Attributes as OA;

/** Ступени воронки за период. `null` — маркетплейс ступень не отдаёт: «нет данных», не ноль. */
#[OA\Schema(
    schema: 'FunnelStagesResponse',
    required: ['impressions', 'card_views', 'cart_adds', 'orders', 'revenue', 'buyouts', 'cancels', 'returns'],
    properties: [
        new OA\Property(property: 'impressions', type: 'integer', nullable: true),
        new OA\Property(property: 'card_views', type: 'integer', nullable: true),
        new OA\Property(property: 'cart_adds', type: 'integer', nullable: true),
        new OA\Property(property: 'orders', type: 'integer', nullable: true),
        new OA\Property(property: 'revenue', description: 'Выручка заказов, ₽ десятичной строкой', type: 'string', example: '30000.50', nullable: true),
        new OA\Property(property: 'buyouts', type: 'integer', nullable: true),
        new OA\Property(property: 'cancels', type: 'integer', nullable: true),
        new OA\Property(property: 'returns', type: 'integer', nullable: true),
    ],
)]
final readonly class FunnelStagesResponse
{
    public function __construct(private FunnelReportRow $row)
    {
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        $values = $this->row->values;
        $revenue = $values['revenue_minor'] ?? null;

        return [
            'impressions' => $values['impressions'] ?? null,
            'card_views' => $values['card_views'] ?? null,
            'cart_adds' => $values['cart_adds'] ?? null,
            'orders' => $values['orders'] ?? null,
            'revenue' => null === $revenue ? null : Money::fromMinor($revenue, 'RUB')->toDecimalString(),
            'buyouts' => $values['buyouts'] ?? null,
            'cancels' => $values['cancels'] ?? null,
            'returns' => $values['returns'] ?? null,
        ];
    }
}
