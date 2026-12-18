<?php

declare(strict_types=1);

namespace App\Cash\Exception;

use App\Shared\Domain\Exception\UserFacingException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Нет правила, операции, поиска фразы или версии у активной компании: HTML-страница отвечает 404,
 * JSON API — `{error: {code: not_found, message}}` с прежним текстом страницы.
 */
final class CashAutoRuleNotFoundException extends NotFoundHttpException implements CashApiExceptionInterface, UserFacingException
{
    public function __construct(string $message = 'Не найдено.')
    {
        parent::__construct($message);
    }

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
        return $this->getMessage();
    }
}
