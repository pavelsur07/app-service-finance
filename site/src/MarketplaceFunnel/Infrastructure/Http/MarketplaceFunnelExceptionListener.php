<?php

declare(strict_types=1);

namespace App\MarketplaceFunnel\Infrastructure\Http;

use App\MarketplaceFunnel\Exception\ActiveCompanyChangedException;
use App\MarketplaceFunnel\Exception\InvalidFunnelFilterException;
use Pagerfanta\Exception\OutOfRangeCurrentPageException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Ошибки ввода `/api/marketplace-funnel*` → 422 `{error: {code, message, fields?}}`; смена активной
 * компании после открытия страницы → 409 `company_changed`. Текст `InvalidFunnelFilterException`
 * пользовательский. Прочие исключения — инциденты: их логирует и отдаёт Symfony.
 */
final readonly class MarketplaceFunnelExceptionListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Раньше слушателя babdev/pagerfanta-bundle (приоритет 512): он превращает страницу вне диапазона в 404.
        return [KernelEvents::EXCEPTION => ['onException', 513]];
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!\in_array($event->getRequest()->getPathInfo(), ['/api/marketplace-funnel', '/api/marketplace-funnel/export'], true)) {
            return;
        }
        $exception = $event->getThrowable();
        $error = match (true) {
            $exception instanceof ActiveCompanyChangedException => ['code' => 'company_changed', 'message' => $exception->getMessage()],
            $exception instanceof InvalidFunnelFilterException => ['code' => 'invalid_report_filter', 'message' => $exception->getMessage()],
            $exception instanceof OutOfRangeCurrentPageException => ['code' => 'page_out_of_range', 'message' => 'Запрошенная страница не существует.'],
            $exception instanceof HttpExceptionInterface && 422 === $exception->getStatusCode() => ['code' => 'validation_failed', 'message' => 'Проверьте параметры отчёта.'],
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

        $event->setResponse(new JsonResponse(['error' => $error], $exception instanceof ActiveCompanyChangedException ? 409 : 422));
    }
}
