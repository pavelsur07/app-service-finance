<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

final class InvalidCashFileMappingException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public function __construct(string $message = 'Некорректный mapping: разрешены только известные поля со строковым значением или null.')
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'cash_import_mapping_invalid';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
