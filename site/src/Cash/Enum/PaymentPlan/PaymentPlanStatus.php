<?php

declare(strict_types=1);

namespace App\Cash\Enum\PaymentPlan;

enum PaymentPlanStatus: string
{
    case DRAFT = 'DRAFT';
    case PLANNED = 'PLANNED';
    case APPROVED = 'APPROVED';
    case PAID = 'PAID';
    case CANCELED = 'CANCELED';

    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Черновик',
            self::PLANNED => 'Запланировано',
            self::APPROVED => 'Согласовано',
            self::PAID => 'Оплачено',
            self::CANCELED => 'Отменено',
        };
    }
}
