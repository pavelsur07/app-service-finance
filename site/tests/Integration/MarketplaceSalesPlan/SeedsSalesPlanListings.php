<?php

declare(strict_types=1);

namespace App\Tests\Integration\MarketplaceSalesPlan;

use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Компания с листингами Ozon (`L_OZON`) и WB (`L_WB`) и чужая компания с листингом `FOREIGN`.
 *
 * @property EntityManagerInterface $em
 * @property Connection $connection
 */
trait SeedsSalesPlanListings
{
    private const COMPANY_ID = '11111111-1111-1111-1111-000000004001';
    private const OTHER_COMPANY_ID = '11111111-1111-1111-1111-000000004002';
    private const L_OZON = '33333333-3333-3333-3333-000000004001';
    private const L_WB = '33333333-3333-3333-3333-000000004002';
    private const FOREIGN = '33333333-3333-3333-3333-000000004009';

    private function seedListings(): void
    {
        $owner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000004001')->withEmail('sales-plan@example.test')->build();
        $company = CompanyBuilder::aCompany()->withId(self::COMPANY_ID)->withOwner($owner)->build();
        $otherOwner = UserBuilder::aUser()->withId('22222222-2222-2222-2222-000000004002')->withEmail('sales-plan-2@example.test')->build();
        $other = CompanyBuilder::aCompany()->withId(self::OTHER_COMPANY_ID)->withOwner($otherOwner)->build();
        foreach ([$owner, $company, $otherOwner, $other] as $entity) {
            $this->em->persist($entity);
        }

        $listings = [
            self::L_OZON => [$company, MarketplaceType::OZON, '0012345'],
            self::L_WB => [$company, MarketplaceType::WILDBERRIES, '777001'],
            self::FOREIGN => [$other, MarketplaceType::OZON, '0099999'],
        ];
        foreach ($listings as $id => [$owning, $marketplace, $sku]) {
            $this->em->persist(
                MarketplaceListingBuilder::aListing()
                    ->withId($id)
                    ->forCompany($owning)
                    ->withMarketplace($marketplace)
                    ->withMarketplaceSku($sku)
                    ->withSupplierSku('ART-'.$sku)
                    ->withName('Товар '.$sku)
                    ->build(),
            );
        }
        $this->em->flush();
        $this->em->clear();
    }

    private function seedCostPrice(string $listingId, string $from, string $price): void
    {
        $this->connection->insert('marketplace_inventory_cost_prices', [
            'id' => Uuid::uuid7()->toString(),
            'company_id' => self::COMPANY_ID,
            'listing_id' => $listingId,
            'effective_from' => $from,
            'price_amount' => $price,
            'price_currency' => 'RUB',
            'created_at' => '2026-11-30 10:00:00',
        ]);
    }

    /**
     * @phpstan-impure
     *
     * @return list<array{listing_id: string, plan_date: string, channel: string, sales_qty: int, sales_amount_minor: int, cost_amount_minor: int}>
     */
    private function planRows(string $companyId = self::COMPANY_ID): array
    {
        /** @var list<array{listing_id: string, plan_date: string, channel: string, sales_qty: int, sales_amount_minor: int, cost_amount_minor: int}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT listing_id, plan_date, channel, sales_qty, sales_amount_minor, cost_amount_minor
             FROM msp_plan_day WHERE company_id = ? ORDER BY listing_id, plan_date',
            [$companyId],
        );

        return $rows;
    }
}
