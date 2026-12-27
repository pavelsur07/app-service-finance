<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Infrastructure\Http;

use App\MarketplaceSalesPlan\Exception\ActiveCompanyChangedException;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Exception\SalesPlanConflictException;
use App\MarketplaceSalesPlan\Exception\SalesPlanImportOutdatedException;
use App\MarketplaceSalesPlan\Exception\SalesPlanListingNotFoundException;
use Pagerfanta\Exception\OutOfRangeCurrentPageException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Ошибки `/api/marketplace-sales-plan/*` → `{error: {code, message, fields?}}`: ввод — 422, листинга нет — 404, план
 * изменили в другом месте или сменили активную компанию — 409. Тексты исключений модуля пользовательские: остров
 * показывает их как есть. Прочие исключения — инциденты: их логирует и отдаёт Symfony.
 */
final readonly class SalesPlanExceptionListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Раньше слушателя babdev/pagerfanta-bundle (приоритет 512): он превращает страницу вне диапазона в 404.
        return [KernelEvents::EXCEPTION => ['onException', 513]];
    }

    public function onException(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/marketplace-sales-plan/')) {
            return;
        }
        $exception = $event->getThrowable();
        [$status, $code, $message] = match (true) {
            $exception instanceof ActiveCompanyChangedException => [409, 'company_changed', $exception->getMessage()],
            $exception instanceof SalesPlanConflictException, $exception instanceof SalesPlanImportOutdatedException => [409, 'plan_changed', $exception->getMessage()],
            $exception instanceof SalesPlanListingNotFoundException => [404, 'listing_not_found', $exception->getMessage()],
            $exception instanceof InvalidSalesPlanException => [422, 'invalid_sales_plan', $exception->getMessage()],
            $exception instanceof OutOfRangeCurrentPageException => [422, 'page_out_of_range', 'Запрошенная страница не существует.'],
            $exception instanceof HttpExceptionInterface && 422 === $exception->getStatusCode() => [422, 'validation_failed', 'Проверьте введённые данные.'],
            default => [0, '', ''],
        };
        if (0 === $status) {
            return;
        }

        $error = ['code' => $code, 'message' => $message];
        $previous = $exception->getPrevious();
        if ($previous instanceof ValidationFailedException) {
            foreach ($previous->getViolations() as $violation) {
                $error['fields'][$violation->getPropertyPath()] ??= (string) $violation->getMessage();
            }
        }
        $event->setResponse(new JsonResponse(['error' => $error], $status));
    }
}
