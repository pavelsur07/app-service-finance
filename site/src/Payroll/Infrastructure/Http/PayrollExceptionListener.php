<?php

declare(strict_types=1);

namespace App\Payroll\Infrastructure\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;

#[AsEventListener]
final readonly class PayrollExceptionListener
{
    public function __invoke(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        if ('payroll_change' === $event->getRequest()->attributes->get('_route') && $exception instanceof \DomainException) {
            $event->setResponse(new JsonResponse(['error' => ['code' => 'payroll_invalid', 'message' => $exception->getMessage()]], 422));
        }
    }
}
