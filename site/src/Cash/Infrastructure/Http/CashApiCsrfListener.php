<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Http;

use App\Cash\Exception\CashInvalidCsrfException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Один CSRF-токен на все изменяющие запросы `/api/cash/*`: заголовок `X-CSRF-Token`, id `cash_api`
 * (страница кладёт его в `data-props` острова). Контроллеры токен не проверяют — забыть нельзя.
 * Приоритет ниже firewall (8): сессия уже поднята, неавторизованного firewall отправит на вход раньше.
 * Маршрут узнаётся по имени `api_cash_*` (router, 32, уже отработал), а не по сырому пути: роутер сопоставляет
 * декодированный путь, и `/api/%63ash/…` по префиксу прошёл бы мимо проверки.
 */
final readonly class CashApiCsrfListener implements EventSubscriberInterface
{
    public const TOKEN_ID = 'cash_api';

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
        if (!$event->isMainRequest() || $request->isMethodSafe() || !\is_string($route) || !str_starts_with($route, 'api_cash_')) {
            return;
        }

        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', '')))) {
            throw new CashInvalidCsrfException();
        }
    }
}
