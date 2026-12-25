<?php

declare(strict_types=1);

namespace App\Deals\Enum;

enum DealChannel: string
{
    case SHOP = 'shop';
    case RETAIL = 'retail';
    case WHOLESALE = 'wholesale';
    case SERVICES = 'services';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::SHOP => 'Магазин',
            self::RETAIL => 'Розница',
            self::WHOLESALE => 'Опт',
            self::SERVICES => 'Услуги',
            self::OTHER => 'Другое',
        };
    }
}
