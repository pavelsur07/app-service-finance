<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Cash\Enum\Transaction\CashflowCategoryMoveDirection;

final class CashflowCategoryMoveException extends \DomainException
{
    public static function system(): self
    {
        return new self('Системную категорию нельзя перемещать.');
    }

    public static function gone(): self
    {
        return new self('Статья удалена. Обновите страницу.');
    }

    public static function atEdge(string $name, CashflowCategoryMoveDirection $direction): self
    {
        return new self(\sprintf('Статья «%s» уже %s среди соседних.', $name, CashflowCategoryMoveDirection::UP === $direction ? 'первая' : 'последняя'));
    }

    public static function systemNeighbour(string $name): self
    {
        return new self(\sprintf('Статью «%s» нельзя переставить через системную.', $name));
    }

    public static function noRoom(): self
    {
        return new self('Между системными статьями не осталось места. Задайте поле «Сортировка» в карточках статей.');
    }
}
