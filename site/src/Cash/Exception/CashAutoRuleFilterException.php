<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Неверный период или фильтр страниц автоправил: HTML-страница отвечает 422, JSON API —
 * `{error: {code: invalid_filter, message}}` с тем же текстом.
 */
final class CashAutoRuleFilterException extends UnprocessableEntityHttpException implements CashApiExceptionInterface, UserFacingException
{
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }

    public function httpStatus(): int
    {
        return 422;
    }

    public function errorCode(): string
    {
        return 'invalid_filter';
    }

    public function publicMessage(): string
    {
        return $this->getMessage();
    }
}
