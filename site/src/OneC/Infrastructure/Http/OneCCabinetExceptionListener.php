<?php

declare(strict_types=1);

namespace App\OneC\Infrastructure\Http;

use App\OneC\Exception\ConnectionNotFoundException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/** Ошибки кабинетного `/api/onec/connections/*` → `{error: {code, message, fields?}}`. Обмен с базой (`/api/onec/v1`) отвечает сам. */
final class OneCCabinetExceptionListener implements EventSubscriberInterface
{
    private const HTTP_CODES = [
        400 => ['bad_request', 'Некорректный запрос.'],
        401 => ['unauthenticated', 'Войдите в приложение.'],
        403 => ['access_denied', 'Доступ запрещён.'],
        404 => ['not_found', 'Не найдено.'],
        405 => ['method_not_allowed', 'Недопустимый метод запроса.'],
        422 => ['validation_failed', 'Проверьте параметры запроса.'],
    ];

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 0]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/onec/connections/')) {
            return;
        }
        $exception = $event->getThrowable();
        $status = match (true) {
            $exception instanceof ConnectionNotFoundException => 404,
            $exception instanceof HttpExceptionInterface => $exception->getStatusCode(),
            default => null,
        };
        if (null === $status || !isset(self::HTTP_CODES[$status])) {
            return;
        }
        [$code, $message] = self::HTTP_CODES[$status];
        $error = ['code' => $code, 'message' => $message];
        $previous = $exception->getPrevious();
        if ($previous instanceof ValidationFailedException) {
            foreach ($previous->getViolations() as $violation) {
                // Без кода — несовпадение типа из разбора запроса, его текст английский.
                $error['fields'][$violation->getPropertyPath()] ??= null === $violation->getCode() ? 'Неверный тип значения.' : (string) $violation->getMessage();
            }
        }
        $event->setResponse(new JsonResponse(['error' => $error], $status, $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : []));
    }
}
