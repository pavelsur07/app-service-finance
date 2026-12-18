<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\Enum;

use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceConnectionState;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class MarketplaceConnectionStateTest extends TestCase
{
    public function testSyncedSellerIsActive(): void
    {
        $connection = $this->seller();
        $connection->markSyncSuccess();

        self::assertSame(MarketplaceConnectionState::ACTIVE, MarketplaceConnectionState::of($connection));
        self::assertTrue(MarketplaceConnectionState::ACTIVE->allowsManualSync());
    }

    public function testSellerWithoutAnySyncIsLoading(): void
    {
        $state = MarketplaceConnectionState::of($this->seller());

        self::assertSame(MarketplaceConnectionState::LOADING, $state);
        self::assertTrue($state->allowsManualSync());
    }

    /** У Performance нет первичной загрузки: lastSyncAt он не ведёт. */
    public function testPerformanceWithoutSyncIsActive(): void
    {
        $connection = new MarketplaceConnection(Uuid::uuid4()->toString(), CompanyBuilder::aCompany()->build(), MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE);

        self::assertSame(MarketplaceConnectionState::ACTIVE, MarketplaceConnectionState::of($connection));
    }

    public function testDisabledWithoutErrorIsDisabled(): void
    {
        $connection = $this->seller();
        $connection->markSyncSuccess();
        $connection->setIsActive(false);

        $state = MarketplaceConnectionState::of($connection);

        self::assertSame(MarketplaceConnectionState::DISABLED, $state);
        self::assertFalse($state->allowsManualSync());
    }

    public function testDisabledWithErrorIsFailed(): void
    {
        $connection = $this->seller();
        $connection->setIsActive(false);
        $connection->setLastSyncError('Неверный Client-Id');

        $state = MarketplaceConnectionState::of($connection);

        self::assertSame(MarketplaceConnectionState::FAILED, $state);
        self::assertFalse($state->allowsManualSync());
    }

    /** Ошибка у включённого подключения — разовый сбой загрузки, следующая попытка его снимет. */
    public function testActiveWithErrorStaysActive(): void
    {
        $connection = $this->seller();
        $connection->markSyncSuccess();
        $connection->markSyncFailed('timeout');

        self::assertSame(MarketplaceConnectionState::ACTIVE, MarketplaceConnectionState::of($connection));
    }

    /** Отказ ключа важнее выключения: действие — «Обновить ключ», а не «Включить». */
    public function testRejectedKeyWinsOverEverything(): void
    {
        $connection = $this->seller();
        $connection->setIsActive(false);
        $connection->setLastSyncError('x');
        $this->failAuth($connection);

        $state = MarketplaceConnectionState::of($connection);

        self::assertSame(MarketplaceConnectionState::KEY_REJECTED, $state);
        self::assertFalse($state->allowsManualSync());
    }

    public function testEveryStateHasLabelAndTone(): void
    {
        foreach (MarketplaceConnectionState::cases() as $state) {
            self::assertNotSame('', $state->label());
            self::assertContains($state->tone(), ['success', 'warning', 'danger', 'secondary']);
        }
    }

    private function seller(): MarketplaceConnection
    {
        return new MarketplaceConnection(Uuid::uuid4()->toString(), CompanyBuilder::aCompany()->build(), MarketplaceType::OZON);
    }

    private function failAuth(MarketplaceConnection $connection): void
    {
        // Состояние отказа пишет конвейер через DBAL; в unit-тесте ставим поле напрямую.
        $property = new \ReflectionProperty(MarketplaceConnection::class, 'authStatus');
        $property->setValue($connection, \App\Marketplace\Enum\MarketplaceConnectionAuthStatus::FAILED);
    }
}
