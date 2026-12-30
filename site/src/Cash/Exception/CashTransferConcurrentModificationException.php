<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

/**
 * Перевод изменили после того, как пользователь открыл форму правки.
 */
final class CashTransferConcurrentModificationException extends \DomainException implements CashApiExceptionInterface, UserFacingException
{
    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return 'cash_transfer_changed';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
