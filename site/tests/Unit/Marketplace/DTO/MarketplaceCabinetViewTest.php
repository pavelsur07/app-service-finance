<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\DTO;

use App\Marketplace\DTO\MarketplaceCabinetView;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

final class MarketplaceCabinetViewTest extends TestCase
{
    public function testSellerAndPerformanceOfOneMarketplaceAreOneCabinet(): void
    {
        $ozonSeller = $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $ozonAds = $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE);
        $wb = $this->connection(MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER);

        $cabinets = MarketplaceCabinetView::group([$ozonAds, $wb, $ozonSeller]);

        self::assertCount(2, $cabinets);
        self::assertSame(MarketplaceType::OZON, $cabinets[0]->marketplace);
        self::assertSame($ozonSeller, $cabinets[0]->seller);
        self::assertSame($ozonAds, $cabinets[0]->performance);
        self::assertSame($wb, $cabinets[1]->seller);
        self::assertNull($cabinets[1]->performance);
    }

    public function testNameComesFromSellerWhenSellerExists(): void
    {
        $seller = $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::SELLER);
        $ads = $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE);
        $ads->rename('Реклама');
        $seller->rename('Магазин');

        self::assertSame('Магазин', MarketplaceCabinetView::group([$seller, $ads])[0]->name());

        // Стёртое название Seller не воскрешает старое название рекламы: его нельзя ни увидеть, ни поправить.
        $seller->rename(null);
        self::assertNull(MarketplaceCabinetView::group([$seller, $ads])[0]->name());
    }

    public function testCabinetWithOnlyAdsIsNamedByAds(): void
    {
        $ads = $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE);
        $ads->rename('Реклама');

        self::assertSame('Реклама', MarketplaceCabinetView::group([$ads])[0]->name());
    }

    public function testCabinetWithoutNameHasNone(): void
    {
        $seller = $this->connection(MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER);

        self::assertNull(MarketplaceCabinetView::group([$seller])[0]->name());
    }

    public function testOnlyOzonWithoutAdsOffersToConnectAds(): void
    {
        $ozon = MarketplaceCabinetView::group([$this->connection(MarketplaceType::OZON, MarketplaceConnectionType::SELLER)])[0];
        $wb = MarketplaceCabinetView::group([$this->connection(MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER)])[0];
        $ozonWithAds = MarketplaceCabinetView::group([
            $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::SELLER),
            $this->connection(MarketplaceType::OZON, MarketplaceConnectionType::PERFORMANCE),
        ])[0];

        self::assertTrue($ozon->canAddPerformance());
        self::assertFalse($wb->canAddPerformance());
        self::assertFalse($ozonWithAds->canAddPerformance());
    }

    public function testNoConnectionsNoCabinets(): void
    {
        self::assertSame([], MarketplaceCabinetView::group([]));
    }

    private function connection(MarketplaceType $marketplace, MarketplaceConnectionType $type): MarketplaceConnection
    {
        return new MarketplaceConnection(Uuid::uuid4()->toString(), CompanyBuilder::aCompany()->build(), $marketplace, $type);
    }
}
