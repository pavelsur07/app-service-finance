<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/**
 * Операции нет в текущей проверке статей: чужая, удалена, перевод, закрытый период или вне выборки.
 */
final class CashCategoryReviewTransactionNotFoundException extends \RuntimeException
{
    public static function forId(string $transactionId): self
    {
        return new self(sprintf('Операция %s не входит в текущую проверку статей.', $transactionId));
    }
}
