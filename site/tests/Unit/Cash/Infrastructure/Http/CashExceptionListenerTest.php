<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cash\Infrastructure\Http;

use App\Cash\Exception\BalanceNotAvailableBeforeOpeningDateException;
use App\Cash\Infrastructure\Http\CashExceptionListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class CashExceptionListenerTest extends TestCase
{
    public function testFormatsCashApiExceptionAsUnprocessableEntity(): void
    {
        $event = new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('/api/cash/balances'),
            HttpKernelInterface::MAIN_REQUEST,
            new BalanceNotAvailableBeforeOpeningDateException(),
        );

        (new CashExceptionListener())->onKernelException($event);

        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            [
                'error' => [
                    'code' => 'balance_not_available_before_opening_date',
                    'message' => 'Остаток недоступен до даты ввода начального сальдо.',
                ],
            ],
            json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('namedRouteErrors')]
    public function testExplicitJsonRouteOutsideApiUsesDomainStatus(\Throwable $error, int $status, string $code): void
    {
        $request = Request::create('/finance/cash-transactions/id/create-from');
        $request->attributes->set('_route', 'cash_transaction_create_from');
        $event = new ExceptionEvent($this->createMock(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $error);
        (new CashExceptionListener())->onKernelException($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame($code, json_decode((string) $response->getContent(), true)['error']['code']);
    }

    /** @return iterable<array{\Throwable, int, string}> */
    public static function namedRouteErrors(): iterable
    {
        yield [new \App\Cash\Exception\CashTransactionNotFoundException(), 404, 'cash_transaction_not_found'];
        yield [new \App\Cash\Exception\CashInvalidCsrfException(), 403, 'cash_invalid_csrf'];
        yield [new \App\Cash\Exception\CashDocumentOperationException('Недопустимо.'), 422, 'cash_document_operation_not_allowed'];
        yield [new \App\Cash\Exception\CashTransactionMultiSplitException(), 422, 'cash_transaction_multi_split'];
    }

    public function testValidationFailureOnCashApiCarriesFields(): void
    {
        $violations = new ConstraintViolationList([
            new ConstraintViolation('Значение не UUID.', null, [], null, 'accountId', 'abc'),
            new ConstraintViolation('Не больше 200.', null, [], null, 'limit', 201),
        ]);
        $error = new UnprocessableEntityHttpException('', new ValidationFailedException(null, $violations));

        $body = $this->handle('/api/cash/transactions', $error, 422);

        self::assertSame('validation_failed', $body['error']['code']);
        self::assertSame('Проверьте параметры запроса.', $body['error']['message']);
        self::assertSame(['accountId' => 'Значение не UUID.', 'limit' => 'Не больше 200.'], $body['error']['fields']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cashApiHttpErrors')]
    public function testHttpErrorsOnCashApiUseApiFormat(\Throwable $error, int $status, string $code): void
    {
        self::assertSame($code, $this->handle('/api/cash/transactions/x', $error, $status)['error']['code']);
    }

    /** @return iterable<string, array{\Throwable, int, string}> */
    public static function cashApiHttpErrors(): iterable
    {
        yield 'нет доступа' => [new AccessDeniedHttpException(), 403, 'access_denied'];
        yield 'нет маршрута' => [new NotFoundHttpException(), 404, 'not_found'];
        yield 'не тот метод' => [new MethodNotAllowedHttpException(['GET']), 405, 'method_not_allowed'];
        yield 'кривой JSON' => [new BadRequestHttpException(), 400, 'bad_request'];
    }

    public function testDomainRuleOnCashApiIs422WithItsMessage(): void
    {
        $body = $this->handle('/api/cash/transactions/x', new \DomainException('Период закрыт.'), 422);

        self::assertSame(['error' => ['code' => 'domain_rule_violated', 'message' => 'Период закрыт.']], $body);
    }

    public function testLeavesIncidentsAndOtherApisToSymfony(): void
    {
        foreach ([['/api/cash/transactions', new \RuntimeException('bug')], ['/api/marketplace/x', new \DomainException('x')], ['/api/marketplace/x', new NotFoundHttpException()]] as [$path, $error]) {
            $event = new ExceptionEvent($this->createMock(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST, $error);
            (new CashExceptionListener())->onKernelException($event);
            self::assertNull($event->getResponse(), $path);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function handle(string $path, \Throwable $error, int $status): array
    {
        $event = new ExceptionEvent($this->createMock(HttpKernelInterface::class), Request::create($path), HttpKernelInterface::MAIN_REQUEST, $error);
        (new CashExceptionListener())->onKernelException($event);
        $response = $event->getResponse();
        self::assertNotNull($response);
        self::assertSame($status, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    public function testIgnoresHtmlRequest(): void
    {
        $event = new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            Request::create('/accounts/example/edit'),
            HttpKernelInterface::MAIN_REQUEST,
            new BalanceNotAvailableBeforeOpeningDateException(),
        );

        (new CashExceptionListener())->onKernelException($event);

        self::assertNull($event->getResponse());
    }
}
