<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/**
 * ЦБ РФ не ответил, ответил не 200 или не XML (заглушка «технические работы»). Ожидаемый сбой:
 * загрузка курсов повторится по расписанию.
 */
final class CbrUnavailableException extends \RuntimeException
{
    public static function transport(\Throwable $previous): self
    {
        return new self(sprintf('CBR is unavailable: %s', $previous::class), 0, $previous);
    }

    public static function status(int $status): self
    {
        return new self(sprintf('CBR responded with HTTP %d', $status));
    }

    public static function notXml(): self
    {
        return new self('CBR answer is not XML');
    }
}
