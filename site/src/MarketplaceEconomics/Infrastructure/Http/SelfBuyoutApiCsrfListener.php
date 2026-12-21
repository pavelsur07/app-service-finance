<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Http;

use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutCsrfException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Один CSRF-токен на изменяющие запросы отметок самовыкупа: заголовок `X-CSRF-Token`, id `marketplace_self_buyouts`
 * (страница отчёта кладёт его в `data-props` острова). Контроллеры токен не проверяют — забыть нельзя.
 * Маршрут узнаётся по имени (роутер уже отработал), а не по сырому пути. Приоритет ниже firewall (8).
 */
final readonly class SelfBuyoutApiCsrfListener implements EventSubscriberInterface
{
    public const TOKEN_ID = 'marketplace_self_buyouts';
    public const ROUTE_PREFIX = 'api_marketplace_economics_self_buyouts';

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
        if (!$event->isMainRequest() || $request->isMethodSafe() || !\is_string($route) || !str_starts_with($route, self::ROUTE_PREFIX)) {
            return;
        }
        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', '')))) {
            throw new InvalidSelfBuyoutCsrfException();
        }
    }
}
