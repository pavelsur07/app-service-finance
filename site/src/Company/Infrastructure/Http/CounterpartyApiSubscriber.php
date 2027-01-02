<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Http;

use App\Company\Exception\CounterpartyAlreadySavedException;
use App\Company\Exception\CounterpartyDisplayNameNotApplicableException;
use App\Company\Exception\CounterpartyInnAlreadyExistsException;
use App\Company\Exception\CounterpartyNotFoundException;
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

/** CSRF и формат ошибок JSON API справочника контрагентов (маршруты `api_counterparties_*`). */
final readonly class CounterpartyApiSubscriber implements EventSubscriberInterface
{
    public const string TOKEN_ID = 'counterparties_api';
    private const string ROUTES = 'api_counterparties_';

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
        if (!$this->tokens->isTokenValid(new CsrfToken('api_projects_create' === $request->attributes->get('_route') ? 'projects_api' : self::TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', '')))) {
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
            $exception instanceof CounterpartyNotFoundException => self::error(404, 'not_found', 'Контрагент не найден.'),
            $exception instanceof CounterpartyAlreadySavedException => self::error(409, 'counterparty_already_saved', $exception->getMessage()),
            $exception instanceof CounterpartyInnAlreadyExistsException => self::error(422, 'validation_failed', 'Проверьте поля формы.', ['inn' => $exception->getMessage()]),
            $exception instanceof CounterpartyDisplayNameNotApplicableException, $exception instanceof \DomainException => self::error(422, 'domain_rule_violated', $exception->getMessage()),
            $exception instanceof HttpExceptionInterface => self::httpError($exception),
            $exception instanceof \Doctrine\DBAL\Exception\UniqueConstraintViolationException && 'api_projects_create' === $event->getRequest()->attributes->get('_route') => self::error(409, 'project_conflict', 'Ключ повтора занят.'),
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
            403 => self::error(403, 'access_denied', 'Доступ запрещён или неверный CSRF токен.'),
            404 => self::error(404, 'not_found', 'Контрагент не найден.'),
            422 => self::error(422, 'validation_failed', 'Проверьте поля формы.', $fields),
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
        return 'api_projects_create' === $request->attributes->get('_route') || str_starts_with((string) $request->attributes->get('_route'), self::ROUTES);
    }
}
