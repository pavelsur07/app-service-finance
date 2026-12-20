<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Http;

use Symfony\Component\HttpFoundation\Request;

/**
 * Кто ждёт ответ — скрипт или пользователь: для сквозных гейтов, которые отвечают вместо контроллера.
 */
final class ClientFormat
{
    public static function wantsJson(Request $request): bool
    {
        return $request->isXmlHttpRequest()
            || str_starts_with($request->getPathInfo(), '/api/')
            || str_contains((string) $request->headers->get('Accept', ''), 'application/json')
            || 'json' === $request->getContentTypeFormat();
    }

    /**
     * Ответ откроется страницей. `fetch` без своих заголовков узнаётся только по `Sec-Fetch-Dest`;
     * браузер без этого заголовка считается открывающим страницу. У ответа на HEAD тела нет — показать нечего.
     */
    public static function isPageNavigation(Request $request): bool
    {
        return !$request->isXmlHttpRequest() && !$request->isMethod('HEAD') && 'document' === $request->headers->get('Sec-Fetch-Dest', 'document');
    }
}
