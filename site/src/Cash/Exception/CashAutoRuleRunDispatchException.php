<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;

/** Очередь недоступна: запуск остался неподтверждённым, отправку можно повторить. */
final class CashAutoRuleRunDispatchException extends \RuntimeException implements CashApiExceptionInterface, UserFacingException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('Не удалось отправить запуск в очередь. Повторите отправку.', previous: $previous);
    }

    public function httpStatus(): int
    {
        return 503;
    }

    public function errorCode(): string
    {
        return 'auto_rule_run_dispatch_failed';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
