<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

final class CashTransferNotFoundException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public function __construct()
    {
        parent::__construct('Перевод не найден.');
    }

    public function httpStatus(): int
    {
        return 404;
    }

    public function errorCode(): string
    {
        return 'cash_transfer_not_found';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
