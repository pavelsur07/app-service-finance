<?php

declare(strict_types=1);

namespace App\Deals\Enum;

enum DealAdjustmentType: string
{
    case RETURN = 'return';
    case DISCOUNT = 'discount';
    case CORRECTION = 'correction';

    public function label(): string
    {
        return match ($this) {
            self::RETURN => 'Возврат',
            self::DISCOUNT => 'Скидка',
            self::CORRECTION => 'Исправление',
        };
    }
}
