<?php

declare(strict_types=1);

namespace App\OneC\Enum;

/** Статус счёта на экране: отмена важнее оплаты, незнакомое и пустое значение 1С — UNKNOWN. */
enum InvoiceStatus: string
{
    case NOT_PAID = 'not_paid';
    case PARTIALLY_PAID = 'partially_paid';
    case PAID = 'paid';
    case CANCELLED = 'cancelled';
    case UNKNOWN = 'unknown';

    public static function of(bool $cancelled, ?string $status): self
    {
        return $cancelled ? self::CANCELLED : self::tryFrom($status ?? '') ?? self::UNKNOWN;
    }
}
