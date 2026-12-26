<?php

declare(strict_types=1);

namespace App\Deals\Enum;

enum ChargeKind: string
{
    case GOODS = 'goods';
    case MATERIAL = 'material';
    case SERVICE = 'service';

    public function label(): string
    {
        return match ($this) {
            self::GOODS => 'Товар',
            self::MATERIAL => 'Материал',
            self::SERVICE => 'Услуга, работа',
        };
    }
}
