<?php

declare(strict_types=1);

namespace App\Deals\Infrastructure\Http;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Один CSRF-токен на все изменяющие запросы `/api/deals/*`: заголовок `X-CSRF-Token`, id `deals_api`
 * (страница кладёт его в `data-props` острова). Приоритет и выбор по имени маршрута — как в CashApiCsrfListener.
 */
final readonly class DealsApiCsrfListener implements EventSubscriberInterface
{
    public const TOKEN_ID = 'deals_api';

    public function __construct(private CsrfTokenManagerInterface $tokens)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 0]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (!$event->isMainRequest() || $request->isMethodSafe() || !\is_string($route) || !str_starts_with($route, 'api_deal_')) {
            return;
        }

        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', '')))) {
            $event->setResponse(new JsonResponse(['error' => ['code' => 'invalid_csrf', 'message' => 'Страница устарела. Обновите её и попробуйте ещё раз.']], 403));
        }
    }
}
