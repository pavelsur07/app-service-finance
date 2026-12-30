<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

/** Хранилище файлов не приняло загруженную выписку: повтор имеет смысл. */
final class CashImportStorageException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public function __construct(\Throwable $previous)
    {
        parent::__construct('Не удалось сохранить файл импорта.', 0, $previous);
    }

    public function httpStatus(): int
    {
        return 503;
    }

    public function errorCode(): string
    {
        return 'cash_import_storage_failed';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
