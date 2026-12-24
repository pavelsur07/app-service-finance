<?php

declare(strict_types=1);

namespace App\Deals\Enum;

enum DealStatus: string
{
    case DRAFT = 'draft';
    case CONFIRMED = 'confirmed';
    case CANCELLED = 'cancelled';
    case CLOSED = 'closed';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Черновик',
            self::CONFIRMED => 'Подтверждена',
            self::CANCELLED => 'Отменена',
            self::CLOSED => 'Закрыта',
        };
    }
}
