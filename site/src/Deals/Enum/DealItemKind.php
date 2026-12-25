<?php

declare(strict_types=1);

namespace App\Deals\Enum;

enum DealItemKind: string
{
    case GOOD = 'good';
    case SERVICE = 'service';
    case WORK = 'work';
    case TRIP = 'trip';

    public function label(): string
    {
        return match ($this) {
            self::GOOD => 'Товар',
            self::SERVICE => 'Услуга',
            self::WORK => 'Работа',
            self::TRIP => 'Поездка',
        };
    }
}
