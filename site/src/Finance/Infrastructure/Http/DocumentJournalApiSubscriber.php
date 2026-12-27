<?php

declare(strict_types=1);

namespace App\Finance\Infrastructure\Http;

use App\Finance\Exception\PLCategoryInUseException;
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

/** CSRF и формат ошибок JSON API журнала документов и «Категорий ОПиУ». */
final readonly class DocumentJournalApiSubscriber implements EventSubscriberInterface
{
    public const TOKEN_ID = 'finance_documents_api';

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
        $request = $event->getRequest();
        if (!self::matches($request)) {
            return;
        }
        $exception = $event->getThrowable();
        if ($exception instanceof \DomainException || $exception instanceof PLCategoryInUseException) {
            $event->setResponse(new JsonResponse(['error' => ['code' => 'domain_rule_violated', 'message' => $exception->getMessage()]], 422));

            return;
        }
        if (!$exception instanceof HttpExceptionInterface) {
            return;
        }
        $status = $exception->getStatusCode();
        $error = match ($status) {
            400 => ['code' => 'bad_request', 'message' => 'Некорректный запрос.'],
            403 => ['code' => 'access_denied', 'message' => 'Доступ запрещён или неверный CSRF токен.'],
            404 => ['code' => 'not_found', 'message' => ('pl_category_assistant' === $request->attributes->get('_route') || str_starts_with((string) $request->attributes->get('_route'), 'api_finance_pl_categories')) ? 'Статья не найдена.' : 'Документ не найден.'],
            422 => ['code' => 'validation_failed', 'message' => 'Некорректные данные запроса.'],
            default => null,
        };
        if (null !== $error) {
            $event->setResponse(new JsonResponse(['error' => $error], $status, $exception->getHeaders()));
        }
    }

    private static function matches(Request $request): bool
    {
        $route = $request->attributes->get('_route');

        return \in_array($route, [
            'api_finance_documents',
            'api_finance_documents_operations',
            'api_finance_documents_deleted',
            'api_finance_documents_delete',
            'api_finance_documents_restore',
            'api_finance_pl_categories',
            'api_finance_pl_categories_move',
            'pl_category_assistant',
            'api_finance_pl_categories_delete',
        ], true);
    }
}
