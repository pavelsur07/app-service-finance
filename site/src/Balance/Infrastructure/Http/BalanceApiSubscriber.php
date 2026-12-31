<?php

declare(strict_types=1);

namespace App\Balance\Infrastructure\Http;

use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Exception\BalanceLedgerException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/** CSRF и формат ошибок JSON API Баланса (маршруты `api_balance_*`). Коды — как у `BalanceExceptionListener`. */
final readonly class BalanceApiSubscriber implements EventSubscriberInterface
{
    public const string TOKEN_ID = 'balance_api';
    private const string ROUTES = 'api_balance_';

    public function __construct(private CsrfTokenManagerInterface $tokens)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 0], KernelEvents::EXCEPTION => ['onException', 0]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe() || !self::matches($request)) {
            return;
        }
        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', '')))) {
            throw new AccessDeniedHttpException('Неверный CSRF токен.');
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!self::matches($event->getRequest())) {
            return;
        }
        $exception = $event->getThrowable();
        $response = match (true) {
            $exception instanceof BalanceFieldsException => self::error(422, 'balance_validation_failed', $exception->getMessage(), $exception->fields),
            $exception instanceof BalanceLedgerException => self::error($exception->statusCode, match ($exception->statusCode) {
                404 => 'balance_not_found',
                409 => 'balance_conflict',
                default => 'balance_validation_failed',
            }, $exception->getMessage()),
            $exception instanceof UniqueConstraintViolationException => self::error(409, 'balance_conflict', 'Запись с таким кодом или ключом запроса уже существует. Обновите страницу.'),
            $exception instanceof HttpExceptionInterface => self::httpError($exception),
            default => null,
        };
        if (null !== $response) {
            $event->setResponse($response);
        }
    }

    private static function httpError(HttpExceptionInterface $exception): ?JsonResponse
    {
        $previous = $exception->getPrevious();
        $fields = [];
        if ($previous instanceof ValidationFailedException) {
            foreach ($previous->getViolations() as $violation) {
                $fields[$violation->getPropertyPath()] ??= (string) $violation->getMessage();
            }
        }

        return match ($exception->getStatusCode()) {
            400 => self::error(400, 'bad_request', 'Некорректный запрос.'),
            403 => self::error(403, 'access_denied', 'Действие недоступно: нет права, документ уже проведён или устарела страница. Обновите её.'),
            404 => self::error(404, 'balance_not_found', 'Запись не найдена.'),
            422 => self::error(422, 'balance_validation_failed', 'Проверьте поля формы.', $fields),
            default => null,
        };
    }

    /** @param array<string, string> $fields */
    private static function error(int $status, string $code, string $message, array $fields = []): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => $code, 'message' => $message] + ([] === $fields ? [] : ['fields' => $fields])], $status);
    }

    private static function matches(Request $request): bool
    {
        return str_starts_with((string) $request->attributes->get('_route'), self::ROUTES);
    }
}
