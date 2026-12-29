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
        'returns_amount', 'advertising', 'advertising_pct', 'subscriptions', 'subscriptions_pct', 'other_promotion', 'other_promotion_pct', 'total_costs', 'cost_details',
        'commission_per_unit', 'md1_per_unit', 'md2_per_unit', 'full_per_unit', 'roi',
        'stock_qty', 'stock_value', 'sales_qty', 'returns_qty', 'revenue', 'revenue_with_spp', 'spp', 'vat', 'revenue_net', 'cost_price', 'cost_price_sold', 'cost_price_sold_pct', 'cost_price_returns', 'cost_price_returns_pct', 'cost_price_self_buyout', 'gross',
        'commission', 'commission_pct', 'logistics_to', 'logistics_to_pct', 'logistics_back', 'logistics_back_pct', 'acquiring', 'acquiring_pct', 'other_md1', 'other_md1_pct', 'md1', 'md1_pct', 'ads', 'drr',
        'md2', 'md2_pct', 'overhead', 'full', 'full_pct', 'cost_price_per_unit', 'logistics_per_unit', 'cac_per_unit', 'average_check',
        'self_buyout_qty', 'self_buyout', 'self_buyout_per_unit', 'self_buyout_share', 'goods_return',
    ],
    properties: [
        new OA\Property(property: 'returns_amount', description: 'Возвраты уже учтены в выручке, ₽', type: 'string'),
        new OA\Property(property: 'advertising', description: 'Клики и оплата за заказ, ₽', type: 'string'),
        new OA\Property(property: 'advertising_pct', description: 'Клики и оплата за заказ к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'subscriptions', description: 'Подписки и Premium, ₽', type: 'string'),
        new OA\Property(property: 'subscriptions_pct', description: 'Подписки и Premium к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'other_promotion', description: 'Прочее продвижение, ₽', type: 'string'),
        new OA\Property(property: 'other_promotion_pct', description: 'Прочее продвижение к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'total_costs', description: 'Все затраты МП с компенсациями, без НДС и себестоимости, ₽', type: 'string'),
        new OA\Property(property: 'cost_details', type: 'array', items: new OA\Items(
            required: ['measure', 'label', 'amount'],
            properties: [
                new OA\Property(property: 'measure', type: 'string'),
                new OA\Property(property: 'label', type: 'string'),
                new OA\Property(property: 'amount', type: 'string'),
            ],
            type: 'object',
        )),
        new OA\Property(property: 'commission_per_unit', description: 'Средняя комиссия, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'md1_per_unit', description: 'СМ1 на единицу, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'md2_per_unit', description: 'СМ2 на единицу, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'full_per_unit', description: 'СМ3 на единицу, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'roi', description: 'СМ3 к себестоимости, %', type: 'number', nullable: true),
        new OA\Property(property: 'stock_qty', description: 'Известные остатки на конец периода, шт.', type: 'number', nullable: true),
        new OA\Property(property: 'stock_value', description: 'Известная стоимость остатков на конец периода, ₽', type: 'string', nullable: true),
        new OA\Property(property: 'sales_qty', description: 'Продано, шт.', type: 'integer'),
        new OA\Property(property: 'returns_qty', description: 'Возвращено, шт.', type: 'integer'),
        new OA\Property(property: 'revenue', description: 'Выручка до СПП, ₽', type: 'string', example: '3000.00'),
        new OA\Property(property: 'revenue_with_spp', description: 'Выручка с СПП, ₽', type: 'string'),
        new OA\Property(property: 'spp', description: 'СПП и соинвестирование, ₽', type: 'string'),
        new OA\Property(property: 'vat', description: 'НДС к уплате, ₽', type: 'string'),
        new OA\Property(property: 'revenue_net', description: 'Выручка без НДС, ₽', type: 'string'),
        new OA\Property(property: 'cost_price', description: 'Себестоимость за вычетом возвратов и самовыкупов, ₽', type: 'string'),
        new OA\Property(property: 'cost_price_sold', description: 'Себестоимость всех продаж, включая самовыкупы, ₽', type: 'string'),
        new OA\Property(property: 'cost_price_sold_pct', description: 'Итоговая себестоимость после возвратов и восстановления по самовыкупам к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'cost_price_returns', description: 'Возврат себестоимости по возвратам покупателей («+»), ₽', type: 'string'),
        new OA\Property(property: 'cost_price_returns_pct', description: 'Возврат себестоимости по возвратам покупателей («+») к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'cost_price_self_buyout', description: 'Возврат себестоимости по самовыкупам («+»), ₽; в виде «как в отчёте МП» — 0', type: 'string'),
        new OA\Property(property: 'gross', description: 'Выручка без НДС − себестоимость, ₽', type: 'string'),
        new OA\Property(property: 'commission', description: 'Комиссия, ₽', type: 'string'),
        new OA\Property(property: 'commission_pct', description: 'Комиссия к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'logistics_to', description: 'Логистика туда, ₽', type: 'string'),
        new OA\Property(property: 'logistics_to_pct', description: 'Логистика туда к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'logistics_back', description: 'Логистика обратно, ₽', type: 'string'),
        new OA\Property(property: 'logistics_back_pct', description: 'Логистика обратно к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'acquiring', description: 'Эквайринг, ₽', type: 'string'),
        new OA\Property(property: 'acquiring_pct', description: 'Эквайринг к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'other_md1', description: 'Прочие затраты СМ1, ₽', type: 'string'),
        new OA\Property(property: 'other_md1_pct', description: 'Прочие затраты СМ1 к выручке до СПП, %', type: 'number', nullable: true),
        new OA\Property(property: 'md1', description: 'СМ1, ₽', type: 'string'),
        new OA\Property(property: 'md1_pct', description: 'СМ1, % выручки', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'ads', description: 'Всё продвижение, включая рекламу и подписки, ₽', type: 'string'),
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
        new OA\Property(property: 'self_buyout_qty', description: 'Самовыкупы, шт. (учтённые в продажах дня); в виде «как в отчёте МП» — 0', type: 'integer'),
        new OA\Property(property: 'self_buyout', description: 'Вознаграждение агента и потеря товара по обеим целям, ₽', type: 'string'),
        new OA\Property(property: 'self_buyout_per_unit', description: 'Стоимость одного самовыкупа, ₽ (расход — «+»); без самовыкупов — null', type: 'string', nullable: true),
        new OA\Property(property: 'self_buyout_share', description: 'Доля самовыкупов в проданных штуках, %', type: 'number', format: 'float', nullable: true),
        new OA\Property(property: 'goods_return', description: 'Из неё — выкупы ради возврата товара: не входят в продвижение, ДРР и CAC, но входят в СМ2, ₽', type: 'string'),
    ],
)]
final readonly class SkuEconomicsMetricsResponse
{
    public function __construct(private SkuMetrics $metrics)
    {
    }

    /**
     * @return array<string, int|float|string|list<array{measure: string, label: string, amount: string}>|null>
     */
    public function toArray(): array
    {
        $m = $this->metrics;
        $details = [];
        foreach ($m->costDetails() as $measure => $amount) {
            $details[] = ['measure' => $measure, 'label' => SkuMetrics::costLabel($measure), 'amount' => self::rub($amount)];
        }

        return [
            'returns_amount' => self::rub($m->returnsAmount),
            'advertising' => self::rub($m->advertising),
            'advertising_pct' => $m->expensePct($m->advertising),
            'subscriptions' => self::rub($m->subscriptions),
            'subscriptions_pct' => $m->expensePct($m->subscriptions),
            'other_promotion' => self::rub($m->otherPromotion()),
            'other_promotion_pct' => $m->expensePct($m->otherPromotion()),
            'total_costs' => self::rub($m->totalCosts()),
            'cost_details' => $details,
            'commission_per_unit' => self::rub($m->commissionPerUnit()),
            'md1_per_unit' => self::rub($m->md1PerUnit()),
            'md2_per_unit' => self::rub($m->md2PerUnit()),
            'full_per_unit' => self::rub($m->fullPerUnit()),
            'roi' => $m->roi(),
            'stock_qty' => $m->stockQty(),
            'stock_value' => self::rub($m->stockValue()),
            'sales_qty' => $m->salesQty,
            'returns_qty' => $m->returnsQty,
            'revenue' => self::rub($m->revenue),
            'revenue_with_spp' => self::rub($m->revenueWithSpp()),
            'spp' => self::rub($m->spp),
            'vat' => self::rub($m->vat),
            'revenue_net' => self::rub($m->revenueNet()),
            'cost_price' => self::rub($m->costPrice),
            'cost_price_sold' => self::rub($m->costPriceSold()),
            'cost_price_sold_pct' => $m->netCostPricePct(),
            'cost_price_returns' => self::rub($m->costPriceReturns),
            'cost_price_returns_pct' => $m->costPriceReturnsPct(),
            'cost_price_self_buyout' => self::rub($m->costPriceSelfBuyout),
            'gross' => self::rub($m->gross()),
            'commission' => self::rub($m->commission),
            'commission_pct' => $m->expensePct($m->commission),
            'logistics_to' => self::rub($m->logisticsTo),
            'logistics_to_pct' => $m->expensePct($m->logisticsTo),
            'logistics_back' => self::rub($m->logisticsBack),
            'logistics_back_pct' => $m->expensePct($m->logisticsBack),
            'acquiring' => self::rub($m->acquiring),
            'acquiring_pct' => $m->expensePct($m->acquiring),
            'other_md1' => self::rub($m->otherMd1),
            'other_md1_pct' => $m->expensePct($m->otherMd1),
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
            'self_buyout_qty' => $m->selfBuyoutQty,
            'self_buyout' => self::rub($m->selfBuyout),
            'self_buyout_per_unit' => self::rub($m->selfBuyoutPerUnit()),
            'self_buyout_share' => $m->selfBuyoutShare(),
            'goods_return' => self::rub($m->goodsReturn),
        ];
    }

    /** @return ($minor is null ? null : string) */
    private static function rub(?int $minor): ?string
    {
        return null === $minor ? null : Money::fromMinor($minor, 'RUB')->toDecimalString();
    }
}
