<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

/**
 * Граница периода проверки в скрытом поле формы: `Y-m-d H:i:s`.
 */
final readonly class PeriodField
{
    public const FORMAT = 'Y-m-d H:i:s';

    public static function parse(mixed $value): ?\DateTimeImmutable
    {
        $parsed = is_string($value) ? \DateTimeImmutable::createFromFormat('!'.self::FORMAT, $value) : false;

        return false === $parsed ? null : $parsed;
    }
}
