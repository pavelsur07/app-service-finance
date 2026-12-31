<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Infrastructure;

use App\Balance\Exception\BalanceFieldsException;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Http\BalanceApiSubscriber;
use Doctrine\DBAL\Driver\PDO\Exception as DriverException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class BalanceApiSubscriberTest extends TestCase
{
    /** @param array<string, string>|null $fields */
    #[DataProvider('errors')]
    public function testErrorKeepsStatusAndCode(\Throwable $error, int $status, string $code, ?array $fields = null): void
    {
        $event = $this->event($error, 'api_balance_accounts_create');
        $this->subscriber()->onException($event);

        self::assertSame($status, $event->getResponse()?->getStatusCode());
        $body = json_decode((string) $event->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame([$code, $fields], [$body['error']['code'], $body['error']['fields'] ?? null]);
    }

    /** @return iterable<string, array{0: \Throwable, 1: int, 2: string, 3?: array<string, string>}> */
    public static function errors(): iterable
    {
        yield 'не найдено' => [new BalanceLedgerException('Нет.', 404), 404, 'balance_not_found'];
        yield 'устаревшая версия' => [new BalanceLedgerException('Изменён.', 409), 409, 'balance_conflict'];
        yield 'правило учёта' => [new BalanceLedgerException('Нельзя.'), 422, 'balance_validation_failed'];
        yield 'поля' => [new BalanceFieldsException(['code' => 'Занят.']), 422, 'balance_validation_failed', ['code' => 'Занят.']];
        yield 'гонка уникального ключа' => [new UniqueConstraintViolationException(DriverException::new(new \PDOException('duplicate')), null), 409, 'balance_conflict'];
    }

    public function testUnexpectedErrorsAndOtherRoutesAreLeftAlone(): void
    {
        foreach ([[new \LogicException('internal'), 'api_balance_accounts_create'], [new BalanceLedgerException('Нет.'), 'balance_accounts']] as [$error, $route]) {
            $event = $this->event($error, $route);
            $this->subscriber()->onException($event);
            self::assertNull($event->getResponse());
        }
    }

    private function subscriber(): BalanceApiSubscriber
    {
        return new BalanceApiSubscriber($this->createStub(CsrfTokenManagerInterface::class));
    }

    private function event(\Throwable $error, string $route): ExceptionEvent
    {
        $request = Request::create('/');
        $request->attributes->set('_route', $route);

        return new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $error);
    }
}
