<?php

declare(strict_types=1);

namespace App\Finance\Exception;

/**
 * Движение статьи (доход, расход) сменить нельзя: изменился бы ОПиУ закрытого периода, или
 * пересчёт столкнулся с параллельным. Наследует \DomainException: экран импорта показывает
 * его как любой другой отказ импорта.
 */
final class PLCategoryFlowChangeException extends \DomainException
{
    public static function closedPeriod(string $name, \DateTimeImmutable $lockBefore): self
    {
        return new self(sprintf('Нельзя сменить движение статьи «%s»: по ней есть документы в закрытом периоде (раньше %s). Создайте новую статью или откройте период.', $name, $lockBefore->format('d.m.Y')));
    }

    public static function concurrentChange(\Throwable $previous): self
    {
        return new self('Одновременно пересчитывались другие документы ОПиУ, статья не сохранена. Повторите сохранение.', previous: $previous);
    }
}
