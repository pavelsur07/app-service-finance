<?php

declare(strict_types=1);

namespace App\Cash\Exception;

/** Нет такого плана или назначения у текущего пользователя в активной компании. */
final class CashAssignmentNotFoundException extends \DomainException implements CashApiExceptionInterface
{
    public function httpStatus(): int
    {
        return 404;
    }

    public function errorCode(): string
    {
        return 'not_found';
    }

    public function publicMessage(): string
    {
        return 'Назначение не найдено. Обновите страницу.';
    }
}
