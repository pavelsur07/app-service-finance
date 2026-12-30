<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

/**
 * Операции нет в текущей проверке статей: чужая, удалена, перевод, закрытый период или вне выборки.
 */
final class CashCategoryReviewTransactionNotFoundException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public static function forId(string $transactionId): self
    {
        return new self(sprintf('Операция %s не входит в текущую проверку статей.', $transactionId));
    }

    public function httpStatus(): int
    {
        return 404;
    }

    public function errorCode(): string
    {
        return 'cash_category_review_operation_not_found';
    }

    public function publicMessage(): string
    {
        return 'Операция не найдена. Обновите страницу.';
    }
}
