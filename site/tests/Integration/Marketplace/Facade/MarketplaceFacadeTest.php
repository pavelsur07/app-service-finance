<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace\Facade;

use App\Catalog\Entity\Product;
use App\Company\Entity\Company;
use App\Marketplace\Entity\MarketplaceConnection;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Facade\MarketplaceFacade;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MarketplaceFacadeTest extends IntegrationTestCase
{
    private const COMPANY_A_ID = '11111111-1111-1111-1111-000000000a01';
    private const COMPANY_B_ID = '11111111-1111-1111-1111-000000000b01';

    private MarketplaceFacade $facade;

    protected function setUp(): void
    {
        parent::setUp();

        $this->facade = self::getContainer()->get(MarketplaceFacade::class);
    }

    public function testResolveEmptyArrayReturnsEmpty(): void
    {
        $result = $this->facade->resolveListingsToProducts(self::COMPANY_A_ID, []);

        self::assertSame([], $result);
    }

    public function testResolveInvalidCompanyIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->facade->resolveListingsToProducts(
            'not-a-uuid',
            ['55555555-5555-5555-5555-000000000001'],
        );
    }

    public function testResolveInvalidListingIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->facade->resolveListingsToProducts(
            self::COMPANY_A_ID,
            ['not-a-uuid'],
        );
    }

    public function testResolveTooManyListingsThrows(): void
    {
        $manyIds = array_fill(0, 5001, '11111111-1111-1111-1111-111111111111');

        $this->expectException(\InvalidArgumentException::class);

        $this->facade->resolveListingsToProducts(self::COMPANY_A_ID, $manyIds);
    }

    public function testResolveReturnsListingToProductMap(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'company-a-owner@example.test');
        $product = $this->seedProduct(
            $company,
            '33333333-3333-3333-3333-000000000001',
            'SKU-PROD-1',
            'Product 1',
        );

        $listingId = '55555555-5555-5555-5555-000000000001';
        $this->seedListing($company, $product, $listingId, 'PARENT-1', 'L');
        $this->em->flush();

        $result = $this->facade->resolveListingsToProducts(
            self::COMPANY_A_ID,
            [$listingId],
        );

        self::assertArrayHasKey($listingId, $result);
        self::assertSame($product->getId(), $result[$listingId]);
    }

    public function testResolveReturnsNullForOrphanListing(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'company-a-orphan@example.test');

        $orphanId = '55555555-5555-5555-5555-000000000010';
        $this->seedListing($company, null, $orphanId, 'PARENT-ORPHAN', 'M');
        $this->em->flush();

        $result = $this->facade->resolveListingsToProducts(
            self::COMPANY_A_ID,
            [$orphanId],
        );

        self::assertArrayHasKey($orphanId, $result);
        self::assertNull($result[$orphanId]);
    }

    public function testResolveExcludesListingsFromOtherCompanies(): void
    {
        $companyA = $this->seedCompany(self::COMPANY_A_ID, 'iso-a@example.test');
        $companyB = $this->seedCompany(self::COMPANY_B_ID, 'iso-b@example.test', '22222222-2222-2222-2222-000000000b01');

        $productA = $this->seedProduct(
            $companyA,
            '33333333-3333-3333-3333-00000000a001',
            'SKU-A',
            'Product A',
        );

        $listingFromA = '55555555-5555-5555-5555-00000000a001';
        $this->seedListing($companyA, $productA, $listingFromA, 'PARENT-A', 'UNKNOWN');
        $this->em->flush();

        $result = $this->facade->resolveListingsToProducts(
            $companyB->getId(),
            [$listingFromA],
        );

        self::assertArrayNotHasKey($listingFromA, $result);
        self::assertSame([], $result);
    }

    public function testResolveExcludesNonExistentListings(): void
    {
        $this->seedCompany(self::COMPANY_A_ID, 'nonexistent@example.test');
        $this->em->flush();

        $nonExistentId = '99999999-9999-7999-9999-999999999999';

        $result = $this->facade->resolveListingsToProducts(
            self::COMPANY_A_ID,
            [$nonExistentId],
        );

        self::assertArrayNotHasKey($nonExistentId, $result);
        self::assertSame([], $result);
    }

    public function testResolveBatchOf100ListingsReturnsCorrectMap(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'batch@example.test');

        $listingIds = [];
        $expectedMap = [];

        // 60 листингов с привязкой к продукту, 40 orphan-листингов — итого 100.
        for ($i = 1; $i <= 100; ++$i) {
            $listingId = sprintf('66666666-6666-6666-6666-%012d', $i);
            $listingIds[] = $listingId;

            $product = $i <= 60
                ? $this->seedProduct(
                    $company,
                    sprintf('33333333-3333-3333-3333-%012d', 1000 + $i),
                    sprintf('SKU-MAPPED-%03d', $i),
                    sprintf('Mapped Product %03d', $i),
                )
                : null;
            $this->seedListing(
                $company,
                $product,
                $listingId,
                sprintf('PARENT-%03d', $i),
                'UNKNOWN',
            );

            $expectedMap[$listingId] = $product?->getId();
        }

        $this->em->flush();

        $result = $this->facade->resolveListingsToProducts(self::COMPANY_A_ID, $listingIds);

        self::assertCount(100, $result);

        // Сравниваем как множества (порядок ключей в результате не гарантируется).
        ksort($result);
        ksort($expectedMap);
        self::assertSame($expectedMap, $result);
    }

    public function testGetActiveOzonSellerConnectionsReturnsOnlySafeActiveOzonSellerConnections(): void
    {
        $companyA = $this->seedCompany(self::COMPANY_A_ID, 'ozon-a@example.test');
        $companyB = $this->seedCompany(self::COMPANY_B_ID, 'ozon-b@example.test', '22222222-2222-2222-2222-000000000b02');
        $companyC = $this->seedCompany(
            '11111111-1111-1111-1111-000000000c01',
            'ozon-c@example.test',
            '22222222-2222-2222-2222-000000000c02',
        );

        $activeOzonSellerA = $this->seedConnection(
            $companyA,
            '77777777-7777-7777-7777-000000000001',
            MarketplaceType::OZON,
            MarketplaceConnectionType::SELLER,
            true,
            'client-a',
        );

        $this->seedConnection(
            $companyC,
            '77777777-7777-7777-7777-000000000002',
            MarketplaceType::OZON,
            MarketplaceConnectionType::SELLER,
            false,
            'client-inactive',
        );
        $this->seedConnection(
            $companyA,
            '77777777-7777-7777-7777-000000000003',
            MarketplaceType::WILDBERRIES,
            MarketplaceConnectionType::SELLER,
            true,
            'client-wb',
        );
        $this->seedConnection(
            $companyA,
            '77777777-7777-7777-7777-000000000004',
            MarketplaceType::OZON,
            MarketplaceConnectionType::PERFORMANCE,
            true,
            'client-performance',
        );

        $activeOzonSellerB = $this->seedConnection(
            $companyB,
            '77777777-7777-7777-7777-000000000005',
            MarketplaceType::OZON,
            MarketplaceConnectionType::SELLER,
            true,
            'client-b',
        );

        $this->em->flush();

        $all = $this->facade->getActiveOzonSellerConnections();
        self::assertCount(2, $all);

        self::assertSame(
            [$activeOzonSellerA->getId(), $activeOzonSellerB->getId()],
            array_column($all, 'connectionId'),
        );
        self::assertSame(
            [self::COMPANY_A_ID, self::COMPANY_B_ID],
            array_column($all, 'companyId'),
        );
        self::assertSame(
            [MarketplaceType::OZON->value, MarketplaceType::OZON->value],
            array_column($all, 'marketplace'),
        );
        self::assertSame(
            [MarketplaceConnectionType::SELLER->value, MarketplaceConnectionType::SELLER->value],
            array_column($all, 'connectionType'),
        );
        self::assertSame(['client-a', 'client-b'], array_column($all, 'clientId'));

        foreach ($all as $row) {
            self::assertArrayNotHasKey('apiKey', $row);
            self::assertArrayNotHasKey('clientSecret', $row);
            self::assertArrayNotHasKey('credentials', $row);
            self::assertArrayNotHasKey('settings', $row);
        }
    }

    public function testGetActiveOzonSellerConnectionsFiltersByCompanyId(): void
    {
        $companyA = $this->seedCompany(self::COMPANY_A_ID, 'ozon-filter-a@example.test');
        $companyB = $this->seedCompany(self::COMPANY_B_ID, 'ozon-filter-b@example.test', '22222222-2222-2222-2222-000000000b03');

        $this->seedConnection(
            $companyA,
            '77777777-7777-7777-7777-000000000011',
            MarketplaceType::OZON,
            MarketplaceConnectionType::SELLER,
            true,
            'client-filter-a',
        );
        $this->seedConnection(
            $companyB,
            '77777777-7777-7777-7777-000000000012',
            MarketplaceType::OZON,
            MarketplaceConnectionType::SELLER,
            true,
            'client-filter-b',
        );
        $this->em->flush();

        $filtered = $this->facade->getActiveOzonSellerConnections(self::COMPANY_A_ID);

        self::assertCount(1, $filtered);
        self::assertSame(self::COMPANY_A_ID, $filtered[0]['companyId']);
        self::assertSame('77777777-7777-7777-7777-000000000011', $filtered[0]['connectionId']);
        self::assertArrayNotHasKey('apiKey', $filtered[0]);
        self::assertArrayNotHasKey('clientSecret', $filtered[0]);
    }

    public function testGetActiveOzonSellerConnectionsWithInvalidCompanyIdThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->facade->getActiveOzonSellerConnections('not-a-uuid');
    }

    public function testFindListingsByMarketplaceVariantIdsReturnsExactCompanyAndMarketplaceMatches(): void
    {
        $companyA = $this->seedCompany(self::COMPANY_A_ID, 'variant-a@example.test');
        $companyB = $this->seedCompany(
            self::COMPANY_B_ID,
            'variant-b@example.test',
            '22222222-2222-2222-2222-000000000b04',
        );

        $first = $this->seedListing(
            $companyA,
            null,
            '55555555-5555-4555-8555-000000000101',
            '123456',
            '42',
            MarketplaceType::WILDBERRIES,
            '987001',
        );
        $second = $this->seedListing(
            $companyA,
            null,
            '55555555-5555-4555-8555-000000000102',
            '123456',
            '44',
            MarketplaceType::WILDBERRIES,
            '987002',
        );
        $this->seedListing(
            $companyB,
            null,
            '55555555-5555-4555-8555-000000000103',
            '654321',
            '42',
            MarketplaceType::WILDBERRIES,
            '987001',
        );
        $this->seedListing(
            $companyA,
            null,
            '55555555-5555-4555-8555-000000000104',
            'ozon-offer',
            'UNKNOWN',
            MarketplaceType::OZON,
            '987001',
        );
        $this->em->flush();

        $result = $this->facade->findListingsByMarketplaceVariantIds(
            self::COMPANY_A_ID,
            MarketplaceType::WILDBERRIES->value,
            ['987001', '987002', 'missing', '987001'],
        );

        self::assertCount(2, $result);
        self::assertSame([
            'id' => $first->getId(),
            'parentSku' => '123456',
            'variantId' => '987001',
            'size' => '42',
        ], $result['987001']);
        self::assertSame([
            'id' => $second->getId(),
            'parentSku' => '123456',
            'variantId' => '987002',
            'size' => '44',
        ], $result['987002']);
    }

    public function testFindListingsByMarketplaceVariantIdsReturnsEmptyForEmptyInput(): void
    {
        self::assertSame([], $this->facade->findListingsByMarketplaceVariantIds(
            self::COMPANY_A_ID,
            MarketplaceType::WILDBERRIES->value,
            [],
        ));
    }

    public function testExternalMappingPageKeepsWbSizesInactiveAndCatalogMappedListings(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'mapping-page@example.test');
        $product = $this->seedProduct($company, '33333333-3333-4333-8333-000000000901', 'CATALOG', 'Internal product');
        $small = $this->seedListing($company, $product, '55555555-5555-4555-8555-000000000901', '12345', 'S', MarketplaceType::WILDBERRIES, '101');
        $medium = $this->seedListing($company, null, '55555555-5555-4555-8555-000000000902', '12345', 'M', MarketplaceType::WILDBERRIES, '102');
        $medium->setIsActive(false);
        $this->em->flush();
        $this->connection->executeStatement('UPDATE marketplace_listings SET created_at = :at WHERE company_id = :company', ['at' => '2026-11-15 00:00:00', 'company' => self::COMPANY_A_ID]);

        $first = $this->facade->paginateListingsForExternalMapping(self::COMPANY_A_ID, 'wildberries', null, 1, 1);
        $second = $this->facade->paginateListingsForExternalMapping(self::COMPANY_A_ID, 'wildberries', null, 2, 1);
        self::assertSame(2, $first->totalItems);
        self::assertSame(1, $first->perPage);
        self::assertSame(1, $first->page);
        self::assertSame([$medium->getId()], array_column($first->items, 'id'));
        self::assertSame([$small->getId()], array_column($second->items, 'id'));
        self::assertSame('M', $first->items[0]->size);
        self::assertSame('102', $first->items[0]->marketplaceVariantId);
        self::assertFalse($first->items[0]->isActive);
        self::assertTrue($second->items[0]->isActive);
        self::assertSame($product->getId(), $small->getProduct()?->getId());
    }

    public function testExternalMappingPageScopesProviderCompanyAndLiteralSearch(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'mapping-search@example.test');
        $foreign = $this->seedCompany(self::COMPANY_B_ID, 'mapping-foreign@example.test', '22222222-2222-4222-8222-000000000902');
        $wanted = $this->seedListing($company, null, '55555555-5555-4555-8555-000000000911', '001%_', 'UNKNOWN');
        $wanted->setSupplierSku('АРТ-001%_');
        $this->seedListing($company, null, '55555555-5555-4555-8555-000000000912', '001AB', 'UNKNOWN');
        $this->seedListing($company, null, '55555555-5555-4555-8555-000000000913', '001%_', 'S', MarketplaceType::WILDBERRIES);
        $this->seedListing($foreign, null, '55555555-5555-4555-8555-000000000914', '001%_', 'UNKNOWN');
        $this->em->flush();

        $page = $this->facade->paginateListingsForExternalMapping(self::COMPANY_A_ID, 'ozon', 'арт-001%_');
        self::assertSame(1, $page->totalItems);
        self::assertSame([$wanted->getId()], array_column($page->items, 'id'));
        $batch = $this->facade->getListingsMetaByIds(self::COMPANY_A_ID, [$wanted->getId(), '55555555-5555-4555-8555-000000000914']);
        self::assertSame([$wanted->getId()], array_keys($batch));
        self::assertEquals($batch[$wanted->getId()], $page->items[0]);
        self::assertNull($page->items[0]->size);
        self::assertNull($page->items[0]->marketplaceVariantId);
    }

    public function testExternalMappingBlankSearchDoesNotAddLikePredicates(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'mapping-blank-search@example.test');
        $this->seedListing($company, null, '55555555-5555-4555-8555-000000000921', 'SKU', 'UNKNOWN');
        $this->em->flush();
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $page = $this->facade->paginateListingsForExternalMapping(self::COMPANY_A_ID, 'ozon', '   ');
        self::assertSame(1, $page->totalItems);
        /** @var array<string,list<array{sql:string}>> $debug */
        $debug = $holder->getData();
        $queries = array_filter($debug['default'] ?? [], static fn (array $query): bool => str_contains($query['sql'], 'marketplace_listings'));
        self::assertNotEmpty($queries);
        foreach ($queries as $query) {
            self::assertStringNotContainsString(' LIKE ', strtoupper($query['sql']));
        }
    }

    public function testExternalMappingPagePastEndRetainsTotal(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'mapping-empty@example.test');
        $this->seedListing($company, null, '55555555-5555-4555-8555-000000000921', 'SKU', 'UNKNOWN');
        $this->em->flush();

        $page = $this->facade->paginateListingsForExternalMapping(self::COMPANY_A_ID, null, null, 99, 25);
        self::assertSame([], $page->items);
        self::assertSame(1, $page->totalItems);
        self::assertSame(99, $page->page);
        self::assertSame(0, $this->facade->paginateListingsForExternalMapping(self::COMPANY_B_ID, null, null)->totalItems);
    }

    #[DataProvider('invalidExternalMappingFilters')]
    public function testExternalMappingPageRejectsInvalidFilters(?string $marketplace, ?string $search, int $page, int $perPage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->facade->paginateListingsForExternalMapping(self::COMPANY_A_ID, $marketplace, $search, $page, $perPage);
    }

    /** @return iterable<string, array{?string, ?string, int, int}> */
    public static function invalidExternalMappingFilters(): iterable
    {
        yield 'unknown provider' => ['wb', null, 1, 25];
        yield 'page zero' => [null, null, 0, 25];
        yield 'zero size' => [null, null, 1, 0];
        yield 'oversized page' => [null, null, 1, 101];
        yield 'long query' => [null, str_repeat('я', 101), 1, 25];
    }

    public function testConnectionLabelsPreferShopNameThenClientIdThenMarketplace(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'labels-a@example.test');
        $ozon = $this->seedConnection($company, '22222222-2222-4222-8222-0000000000a1', MarketplaceType::OZON, MarketplaceConnectionType::SELLER, true, '123456');
        $wb = $this->seedConnection($company, '22222222-2222-4222-8222-0000000000a2', MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER, true, null);
        $this->em->flush();

        self::assertSame([
            $ozon->getId() => ['label' => 'Ozon · 123456', 'marketplace' => 'Ozon', 'named' => false],
            $wb->getId() => ['label' => 'Wildberries', 'marketplace' => 'Wildberries', 'named' => false],
        ], $this->facade->getConnectionLabels(self::COMPANY_A_ID, [$wb->getId(), $ozon->getId()]));

        $wb->rename('  WB Казань ');
        $this->em->flush();

        self::assertSame(
            ['label' => 'WB Казань', 'marketplace' => 'Wildberries', 'named' => true],
            $this->facade->getConnectionLabels(self::COMPANY_A_ID, [$wb->getId()])[$wb->getId()],
        );
    }

    /** Удалённое, чужое и мусорное — одинаково «удалённый кабинет»: ни названия, ни Client-Id чужой компании. */
    public function testConnectionLabelsHideUnknownAndForeignConnections(): void
    {
        $this->seedCompany(self::COMPANY_A_ID, 'labels-a@example.test', '44444444-4444-4444-8444-0000000000a1');
        $foreignCompany = $this->seedCompany(self::COMPANY_B_ID, 'labels-b@example.test', '44444444-4444-4444-8444-0000000000b1');
        $foreign = $this->seedConnection($foreignCompany, '22222222-2222-4222-8222-0000000000b1', MarketplaceType::OZON, MarketplaceConnectionType::SELLER, true, '999999');
        $foreign->rename('Чужой магазин');
        $this->em->flush();

        $labels = $this->facade->getConnectionLabels(self::COMPANY_A_ID, [$foreign->getId(), '33333333-3333-4333-8333-00000000dead', 'not-a-uuid', 'urn:uuid:33333333-3333-4333-8333-00000000beef']);

        self::assertSame(['label' => 'Нет подключения · 00b1', 'marketplace' => null, 'named' => false], $labels[$foreign->getId()]);
        self::assertSame('Нет подключения · dead', $labels['33333333-3333-4333-8333-00000000dead']['label']);
        self::assertSame('Нет подключения · uuid', $labels['not-a-uuid']['label']);
        self::assertSame('Нет подключения · beef', $labels['urn:uuid:33333333-3333-4333-8333-00000000beef']['label'], 'не uuid-колонке: без 22P02');
        self::assertStringNotContainsString('999999', json_encode($labels, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE));
    }

    public function testConnectionLabelsTellApartEqualNamesAndSortByMarketplace(): void
    {
        $company = $this->seedCompany(self::COMPANY_A_ID, 'labels-a@example.test');
        $wb = $this->seedConnection($company, '22222222-2222-4222-8222-0000000000c2', MarketplaceType::WILDBERRIES, MarketplaceConnectionType::SELLER, true, null);
        $ozon = $this->seedConnection($company, '22222222-2222-4222-8222-0000000000c1', MarketplaceType::OZON, MarketplaceConnectionType::SELLER, true, '1');
        $wb->rename('Магазин');
        $ozon->rename('Магазин');
        $this->em->flush();

        $labels = $this->facade->getConnectionLabels(self::COMPANY_A_ID, ['33333333-3333-4333-8333-0000000000ff', $wb->getId(), $ozon->getId()]);

        self::assertSame(
            ['Магазин · 00c1', 'Магазин · 00c2', 'Нет подключения · 00ff'],
            array_values(array_map(static fn (array $l): string => $l['label'], $labels)),
        );
        self::assertSame([], $this->facade->getConnectionLabels(self::COMPANY_A_ID, []));
    }

    private function seedCompany(
        string $companyId,
        string $ownerEmail,
        ?string $ownerId = null,
    ): Company {
        $userBuilder = UserBuilder::aUser()->withEmail($ownerEmail);
        if (null !== $ownerId) {
            $userBuilder = $userBuilder->withId($ownerId);
        }
        $owner = $userBuilder->build();

        $company = CompanyBuilder::aCompany()
            ->withId($companyId)
            ->withOwner($owner)
            ->withName('Company '.$companyId)
            ->build();

        $this->em->persist($owner);
        $this->em->persist($company);

        return $company;
    }

    private function seedProduct(
        Company $company,
        string $productId,
        string $sku,
        string $name,
    ): Product {
        $product = new Product($productId, $company);
        $product->setSku($sku);
        $product->setName($name);

        $this->em->persist($product);

        return $product;
    }

    private function seedListing(
        Company $company,
        ?Product $product,
        string $listingId,
        string $marketplaceSku,
        string $size,
        MarketplaceType $marketplace = MarketplaceType::OZON,
        ?string $marketplaceVariantId = null,
    ): MarketplaceListing {
        $listing = new MarketplaceListing($listingId, $company, $product, $marketplace);
        $listing->setMarketplaceSku($marketplaceSku);
        $listing->setMarketplaceVariantId($marketplaceVariantId);
        $listing->setSize($size);
        $listing->setPrice('0.00');

        $this->em->persist($listing);

        return $listing;
    }

    private function seedConnection(
        Company $company,
        string $connectionId,
        MarketplaceType $marketplace,
        MarketplaceConnectionType $connectionType,
        bool $isActive,
        ?string $clientId,
    ): MarketplaceConnection {
        $connection = new MarketplaceConnection($connectionId, $company, $marketplace, $connectionType);
        $connection->setApiKey('test-secret');
        $connection->setClientId($clientId);
        $connection->setIsActive($isActive);

        $this->em->persist($connection);

        return $connection;
    }
}
