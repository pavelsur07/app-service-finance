<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Http;

use App\Cash\Exception\CashApiExceptionInterface;
use App\Cash\Exception\CashAssignmentConflictException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Ошибки JSON-эндпоинтов Cash → `{error: {code, message, fields?}}`.
 *
 * Доменные исключения Cash (`CashApiExceptionInterface`) — на любом `/api/*`. На `/api/cash/*`
 * ещё и ошибки HTTP (проверка входа, доступ, маршрут) и `\DomainException`: их тексты уже
 * пользовательские — те же сообщения HTML-страницы показывают во flash. Прочие исключения —
 * инциденты: их логирует и отдаёт Symfony.
 */
final class CashExceptionListener implements EventSubscriberInterface
{
    private const HTTP_CODES = [
        400 => ['bad_request', 'Некорректный запрос.'],
        401 => ['unauthenticated', 'Войдите в приложение.'],
        403 => ['access_denied', 'Доступ запрещён.'],
        404 => ['not_found', 'Не найдено.'],
        405 => ['method_not_allowed', 'Недопустимый метод запроса.'],
        415 => ['unsupported_media_type', 'Требуется JSON.'],
        422 => ['validation_failed', 'Проверьте параметры запроса.'],
    ];

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 0]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $exception = $event->getThrowable();

        if ($exception instanceof CashApiExceptionInterface && str_starts_with($request->getPathInfo(), '/api/')) {
            $event->setResponse(self::error($exception->httpStatus(), $exception->errorCode(), $exception->publicMessage(), ($exception instanceof CashAssignmentConflictException || $exception instanceof \App\Cash\Exception\MoneyAccountInputException) ? $exception->fields() : []));

            return;
        }

        if (!str_starts_with($request->getPathInfo(), '/api/cash/')) {
            return;
        }

        if ($exception instanceof HttpExceptionInterface && isset(self::HTTP_CODES[$exception->getStatusCode()])) {
            [$code, $message] = self::HTTP_CODES[$exception->getStatusCode()];
            $previous = $exception->getPrevious();
            $fields = [];
            if ($previous instanceof ValidationFailedException) {
                foreach ($previous->getViolations() as $violation) {
                    $fields[$violation->getPropertyPath()] ??= (string) $violation->getMessage();
                }
            }
            $response = self::error($exception->getStatusCode(), $code, $message, $fields);
            $response->headers->add($exception->getHeaders());
            $event->setResponse($response);

            return;
        }

        if ($exception instanceof \DomainException) {
            $event->setResponse(self::error(422, 'domain_rule_violated', $exception->getMessage()));
        }
    }

    /**
     * @param array<string, string> $fields
     */
    private static function error(int $status, string $code, string $message, array $fields = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ([] !== $fields) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status);
    }
}
