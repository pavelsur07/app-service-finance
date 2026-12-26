<?php

declare(strict_types=1);

namespace App\Deals\Infrastructure\Http;

use App\Deals\Exception\AccessDenied;
use App\Deals\Exception\DealNotFound;
use App\Deals\Exception\InvalidDealState;
use App\Deals\Exception\ValidationFailed;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/** Ошибки HTTP и отказы сделок на `/api/deals` → `{error: {code, message, fields?}}`; прочие исключения отдаёт Symfony. */
final class DealsExceptionListener implements EventSubscriberInterface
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
        $path = $event->getRequest()->getPathInfo();
        $exception = $event->getThrowable();
        if ('/api/deals' !== $path && !str_starts_with($path, '/api/deals/')) {
            return;
        }
        $refusal = match (true) {
            $exception instanceof AccessDenied => [403, 'access_denied'],
            $exception instanceof DealNotFound => [404, 'not_found'],
            $exception instanceof InvalidDealState => [409, 'invalid_state'],
            $exception instanceof ValidationFailed => [422, 'validation_failed'],
            $exception instanceof \DomainException => [422, 'validation_failed'],
            default => null,
        };
        if (null !== $refusal) {
            $error = ['code' => $refusal[1], 'message' => $exception->getMessage()];
            $payload = [];
            if ($exception instanceof ValidationFailed && [] !== $exception->errors) {
                $error['fields'] = $exception->errors;
                if (isset($error['fields']['existingId'])) {
                    $payload['existingId'] = $error['fields']['existingId'];
                    // apiFetch сохраняет только fields, а публичный контракт также требует existingId в корне.
                }
            }
            $event->setResponse(new JsonResponse(['error' => $error] + $payload, $refusal[0]));

            return;
        }
        if (!$exception instanceof HttpExceptionInterface || !isset(self::HTTP_CODES[$exception->getStatusCode()])) {
            return;
        }

        [$code, $message] = self::HTTP_CODES[$exception->getStatusCode()];
        $error = ['code' => $code, 'message' => $message];
        $previous = $exception->getPrevious();
        if ($previous instanceof ValidationFailedException) {
            foreach ($previous->getViolations() as $violation) {
                // Без кода — несовпадение типа из разбора тела, его текст английский.
                $field = $violation->getPropertyPath();
                if (preg_match('/^charges\[(\d+)\]/', $field, $match)) {
                    $id = $event->getRequest()->getPayload()->all()['charges'][$match[1]]['id'] ?? null;
                    if (is_string($id) && \Ramsey\Uuid\Uuid::isValid($id)) {
                        $field = str_replace($match[0], 'charges['.$id.']', $field);
                    }
                }
                $error['fields'][$field] ??= null === $violation->getCode() ? 'Неверный тип значения.' : (string) $violation->getMessage();
            }
        }

        $event->setResponse(new JsonResponse(['error' => $error], $exception->getStatusCode(), $exception->getHeaders()));
    }
}
