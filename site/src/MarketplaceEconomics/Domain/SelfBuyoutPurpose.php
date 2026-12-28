<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

/**
 * Зачем выкупали: продвижение товара или возврат своего товара с маркетплейса. Из продаж уходят обе цели и обе
 * уменьшают прибыль; в продвижение, ДРР и CAC входит только первая. Цель строк витрины — в ключе разнесения.
 */
enum SelfBuyoutPurpose: string
{
    case PROMOTION = 'promotion';
    case GOODS_RETURN = 'goods_return';

    public function label(): string
    {
        return match ($this) {
            self::PROMOTION => 'Продвижение',
            self::GOODS_RETURN => 'Возврат товара',
        };
    }

    /** Ключ строк прямого переноса. */
    public function allocationKey(): string
    {
        return match ($this) {
            self::PROMOTION => DayEconomicsCalculator::KEY_SELF_BUYOUT,
            self::GOODS_RETURN => DayEconomicsCalculator::KEY_GOODS_RETURN,
        };
    }

    /** Ключ строк переноса доли пулов. */
    public function poolKey(): string
    {
        return match ($this) {
            self::PROMOTION => DayEconomicsCalculator::KEY_SELF_BUYOUT_POOL,
            self::GOODS_RETURN => DayEconomicsCalculator::KEY_GOODS_RETURN_POOL,
        };
    }
}
