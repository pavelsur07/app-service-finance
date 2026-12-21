<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Http;

use App\MarketplaceEconomics\Exception\ActiveCompanyChangedException;
use App\MarketplaceEconomics\Exception\InvalidEconomicsPeriodException;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutCsrfException;
use App\MarketplaceEconomics\Exception\InvalidSelfBuyoutException;
use App\MarketplaceEconomics\Exception\SelfBuyoutNotFoundException;
use Pagerfanta\Exception\OutOfRangeCurrentPageException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Ошибки ввода `/api/marketplace-economics/*` → 422 `{error: {code, message, fields?}}`;
 * смена активной компании после открытия страницы (`ActiveCompanyChangedException`) → 409 `company_changed`;
 * отметка самовыкупа не найдена → 404, неверный CSRF-токен отметок → 403.
 * Тексты `InvalidEconomicsPeriodException` и `InvalidSelfBuyoutException` пользовательские: остров показывает их как есть.
 * Прочие исключения — инциденты: их логирует и отдаёт Symfony.
 */
final readonly class MarketplaceEconomicsExceptionListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Раньше слушателя babdev/pagerfanta-bundle (приоритет 512): он превращает страницу вне диапазона в 404.
        return [KernelEvents::EXCEPTION => ['onException', 513]];
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/marketplace-economics/')) {
            return;
        }
        $exception = $event->getThrowable();
        $selfBuyouts = str_starts_with($event->getRequest()->getPathInfo(), '/api/marketplace-economics/self-buyouts');
        $error = match (true) {
            $exception instanceof InvalidSelfBuyoutException => ['code' => 'invalid_self_buyout', 'message' => $exception->getMessage()],
            $exception instanceof SelfBuyoutNotFoundException => ['code' => 'self_buyout_not_found', 'message' => $exception->getMessage()],
            $exception instanceof InvalidSelfBuyoutCsrfException => ['code' => 'invalid_csrf', 'message' => $exception->getMessage()],
            $exception instanceof ActiveCompanyChangedException => ['code' => 'company_changed', 'message' => $exception->getMessage()],
            $exception instanceof InvalidEconomicsPeriodException => ['code' => 'invalid_report_filter', 'message' => $exception->getMessage()],
            $exception instanceof OutOfRangeCurrentPageException => ['code' => 'page_out_of_range', 'message' => 'Запрошенная страница не существует.'],
            $exception instanceof HttpExceptionInterface && 422 === $exception->getStatusCode() => ['code' => 'validation_failed', 'message' => $selfBuyouts ? 'Проверьте данные отметок.' : 'Проверьте параметры отчёта.'],
            default => null,
        };
        if (null === $error) {
            return;
        }

        $previous = $exception->getPrevious();
        if ($previous instanceof ValidationFailedException) {
            foreach ($previous->getViolations() as $violation) {
                $error['fields'][$violation->getPropertyPath()] ??= (string) $violation->getMessage();
            }
        }

        $status = match (true) {
            $exception instanceof ActiveCompanyChangedException => 409,
            $exception instanceof SelfBuyoutNotFoundException => 404,
            $exception instanceof InvalidSelfBuyoutCsrfException => 403,
            default => 422,
        };
        $event->setResponse(new JsonResponse(['error' => $error], $status));
    }
}
