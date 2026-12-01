<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Sentry;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Отметка «за текущую консольную команду записан `error` или выше» для
 * {@see ConsoleExitCodeReporter}.
 *
 * Отдельный сервис без зависимостей: процессор подключается к каждому логгеру
 * Monolog, и зависимость от логгера здесь создавала бы `logger` при сборке любого
 * канала — его уже нельзя было бы подменить в тестах.
 */
#[AsMonologProcessor]
final class ConsoleErrorLogFlag implements ProcessorInterface
{
    private bool $errorLogged = false;

    public function __invoke(LogRecord $record): LogRecord
    {
        if ($record->level->isHigherThan(Level::Warning)) {
            $this->errorLogged = true;
        }

        return $record;
    }

    public function reset(): void
    {
        $this->errorLogged = false;
    }

    public function errorLogged(): bool
    {
        return $this->errorLogged;
    }
}
