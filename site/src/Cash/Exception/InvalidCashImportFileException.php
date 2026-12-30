<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

final class InvalidCashImportFileException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public function httpStatus(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'cash_import_file_invalid';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
