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
        if (!$event->isMainRequest() || $request->isMethodSafe() || !str_starts_with($request->getPathInfo(), '/api/cash/')) {
            return;
        }

        if (!$this->tokens->isTokenValid(new CsrfToken(self::TOKEN_ID, (string) $request->headers->get('X-CSRF-Token', '')))) {
            throw new CashInvalidCsrfException();
        }
    }
}
