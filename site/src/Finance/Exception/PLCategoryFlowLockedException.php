<?php

declare(strict_types=1);

namespace App\Finance\Exception;

/**
 * Смена движения статьи (доход, расход) изменила бы ОПиУ закрытого периода.
 * Наследует \DomainException: экран импорта показывает его как любой другой отказ импорта.
 */
final class PLCategoryFlowLockedException extends \DomainException
{
    public static function forCategory(string $name, \DateTimeImmutable $lockBefore): self
    {
        return new self(sprintf('Нельзя сменить движение статьи «%s»: по ней есть документы в закрытом периоде (раньше %s). Создайте новую статью или откройте период.', $name, $lockBefore->format('d.m.Y')));
    }
}
