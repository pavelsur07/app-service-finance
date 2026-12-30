<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

final class CashImportNotFoundException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public function httpStatus(): int
    {
        return 404;
    }

    public function errorCode(): string
    {
        return 'cash_import_not_found';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
