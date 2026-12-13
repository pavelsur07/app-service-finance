<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Api\Response;

use App\MarketplaceEconomics\Domain\SkuMetrics;
use App\Shared\Domain\ValueObject\Money;
use OpenApi\Attributes as OA;

/**
 * Показатели строки отчёта R1 — готовые значения `SkuMetrics`: фронт их только показывает.
 * Суммы — рубли десятичной строкой со знаком канона (выручка «+», затраты «−»); проценты — от выручки до СПП.
 */
#[OA\Schema(
    schema: 'SkuEconomicsMetricsResponse',
    required: [
        'sales_qty', 'returns_qty', 'revenue', 'revenue_with_spp', 'spp', 'vat', 'revenue_net', 'cost_price', 'gross',
        'commission', 'logistics_to', 'logistics_back', 'acquiring', 'other_md1', 'md1', 'md1_pct', 'ads', 'drr',
        'md2', 'md2_pct', 'overhead', 'full', 'full_pct', 'cost_price_per_unit', 'logistics_per_unit', 'cac_per_unit', 'average_check',
    ],
    properties: [
        new OA\Property(property: 'sales_qty', description: 'Продано, шт.', type: 'integer'),
        new OA\Property(property: 'returns_qty', description: 'Возвращено, шт.', type: 'integer'),
        new OA\Property(property: 'revenue', description: 'Выручка до СПП, ₽', type: 'string', example: '3000.00'),
        new OA\Property(property: 'revenue_with_spp', description: 'Выручка с СПП, ₽', type: 'string'),
        new OA\Property(property: 'spp', description: 'СПП и соинвестирование, ₽', type: 'string'),
        new OA\Property(property: 'vat', description: 'НДС к уплате, ₽', type: 'string'),
        new OA\Property(property: 'revenue_net', description: 'Выручка без НДС, ₽', type: 'string'),
        new OA\Property(property: 'cost_price', description: 'Себестоимость, ₽', type: 'string'),
        new OA\Property(property: 'gross', description: 'Выручка без НДС − себестоимость, ₽', type: 'string'),
        new OA\Property(property: 'commission', description: 'Комиссия, ₽', type: 'string'),
        new OA\Property(property: 'logistics_to', description: 'Логистика туда, ₽', type: 'string'),
        new OA\Property(property: 'logistics_back', description: 'Логистика обратно, ₽', type: 'string'),
        new OA\Property(property: 'acquiring', description: 'Эквайринг, ₽', type: 'string'),
        new OA\Property(property: 'other_md1', description: 'Прочие затраты СМ1, ₽', type: 'string'),
        new OA\Property(property: 'md1', description: 'СМ1, ₽', type: 'string'),
        new OA\Property(property: 'md1_pct', description: 'СМ1, % выручки', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'ads', description: 'Реклама, ₽', type: 'string'),
        new OA\Property(property: 'drr', description: 'ДРР, %', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'md2', description: 'СМ2, ₽', type: 'string'),
        new OA\Property(property: 'md2_pct', description: 'СМ2, % выручки', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'overhead', description: 'Склад и прочие расходы МП, ₽', type: 'string'),
        new OA\Property(property: 'full', description: 'СМ3, ₽', type: 'string'),
        new OA\Property(property: 'full_pct', description: 'СМ3, % выручки', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'cost_price_per_unit', description: 'Себестоимость единицы, ₽; нет проданных единиц — null', type: 'string', nullable: true),
        new OA\Property(property: 'logistics_per_unit', description: 'Логистика на единицу, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'cac_per_unit', description: 'Реклама на единицу, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'average_check', description: 'Средний чек, ₽', type: 'string', nullable: true),
    ],
)]
final readonly class SkuEconomicsMetricsResponse
{
    public function __construct(private SkuMetrics $metrics)
    {
    }

    /**
     * @return array<string, int|float|string|null>
     */
    public function toArray(): array
    {
        $m = $this->metrics;

        return [
            'sales_qty' => $m->salesQty,
            'returns_qty' => $m->returnsQty,
            'revenue' => self::rub($m->revenue),
            'revenue_with_spp' => self::rub($m->revenueWithSpp()),
            'spp' => self::rub($m->spp),
            'vat' => self::rub($m->vat),
            'revenue_net' => self::rub($m->revenueNet()),
            'cost_price' => self::rub($m->costPrice),
            'gross' => self::rub($m->gross()),
            'commission' => self::rub($m->commission),
            'logistics_to' => self::rub($m->logisticsTo),
            'logistics_back' => self::rub($m->logisticsBack),
            'acquiring' => self::rub($m->acquiring),
            'other_md1' => self::rub($m->otherMd1),
            'md1' => self::rub($m->md1()),
            'md1_pct' => $m->percentOfRevenue($m->md1()),
            'ads' => self::rub($m->ads),
            'drr' => $m->drr(),
            'md2' => self::rub($m->md2()),
            'md2_pct' => $m->percentOfRevenue($m->md2()),
            'overhead' => self::rub($m->overhead),
            'full' => self::rub($m->full()),
            'full_pct' => $m->percentOfRevenue($m->full()),
            'cost_price_per_unit' => self::rub($m->costPricePerUnit()),
            'logistics_per_unit' => self::rub($m->logisticsPerUnit()),
            'cac_per_unit' => self::rub($m->cacPerUnit()),
            'average_check' => self::rub($m->averageCheck()),
        ];
    }

    /** @return ($minor is null ? null : string) */
    private static function rub(?int $minor): ?string
    {
        return null === $minor ? null : Money::fromMinor($minor, 'RUB')->toDecimalString();
    }
}
