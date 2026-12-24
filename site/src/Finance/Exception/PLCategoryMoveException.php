<?php

declare(strict_types=1);

namespace App\Finance\Exception;

use App\Finance\Enum\PLCategoryMoveDirection;

final class PLCategoryMoveException extends \DomainException
{
    public static function atEdge(string $name, PLCategoryMoveDirection $direction): self
    {
        return new self(\sprintf('Статья «%s» уже %s среди соседних.', $name, PLCategoryMoveDirection::UP === $direction ? 'первая' : 'последняя'));
    }
}
