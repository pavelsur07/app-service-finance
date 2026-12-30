<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

/** Шаг импорта не подходит к тому, что лежит в сессии: код говорит экрану, на какой шаг вернуться. */
final class CashImportStateException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    private function __construct(string $message, private readonly string $errorCode, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Файла нет или он относится к другой компании/счёту — загрузить заново. */
    public static function lost(string $message = 'Данные импорта устарели или относятся к другому счёту либо компании. Загрузите файл заново.', ?\Throwable $previous = null): self
    {
        return new self($message, 'cash_import_lost', $previous);
    }

    public static function mappingRequired(string $message = 'Сначала укажите колонки файла.', ?\Throwable $previous = null): self
    {
        return new self($message, 'cash_import_mapping_required', $previous);
    }

    /** Импорт этого файла уже запущен — смотреть результат. */
    public static function started(): self
    {
        return new self('Импорт этого файла уже запущен.', 'cash_import_started');
    }

    /** На экране не то, что сейчас в сессии: файл или план сменился. */
    public static function changed(string $message = 'Файл импорта сменился в другой вкладке. Проверьте данные заново.', ?\Throwable $previous = null): self
    {
        return new self($message, 'cash_import_changed', $previous);
    }

    public function httpStatus(): int
    {
        return 409;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
