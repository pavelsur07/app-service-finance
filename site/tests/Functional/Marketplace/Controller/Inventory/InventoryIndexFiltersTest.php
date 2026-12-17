<?php

declare(strict_types=1);

namespace App\Tests\Functional\Marketplace\Controller\Inventory;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class InventoryIndexFiltersTest extends WebTestCaseBase
{
    private const COMPANY_ID = '11111111-1111-1111-1111-0000000000fa';

    public function testRendersIndexWithoutFilters(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $client->request('GET', '/marketplace/inventory');

        self::assertResponseIsSuccessful();
    }

    public function testRendersIndexWithMarketplaceFilterSelected(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $crawler = $client->request('GET', '/marketplace/inventory?marketplace=ozon');

        self::assertResponseIsSuccessful();
        $selectedOzon = $crawler->filter('[data-inventory-filters] a[aria-current="true"]');
        self::assertSame('Ozon', $selectedOzon->text());
    }

    public function testRendersIndexWithSearchInputValue(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $crawler = $client->request('GET', '/marketplace/inventory?q=test');

        self::assertResponseIsSuccessful();
        $input = $crawler->filter('input[name="q"]');
        self::assertGreaterThan(0, $input->count(), 'Expected q input on page');
        self::assertSame('test', $input->attr('value'));
    }

    public function testGracefulFallbackOnArrayMarketplaceParam(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $client->request('GET', '/marketplace/inventory?marketplace[]=foo');

        self::assertResponseIsSuccessful();
    }

    public function testGracefulFallbackOnArrayQParam(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $client->request('GET', '/marketplace/inventory?q[]=foo');

        self::assertResponseIsSuccessful();
    }

    public function testGracefulFallbackOnArrayPageParam(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $client->request('GET', '/marketplace/inventory?page[]=foo');

        self::assertResponseIsSuccessful();
    }

    public function testEmptyQStringIsIgnored(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $crawler = $client->request('GET', '/marketplace/inventory?q=');

        self::assertResponseIsSuccessful();
        $resetLink = $crawler->filter('a:contains("Сбросить")');
        self::assertSame(0, $resetLink->count(), 'Empty q should not trigger Reset link');
    }

    public function testEmptySearchResultShowsFilteredEmptyState(): void
    {
        $client = static::createClient();

        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);

        $client->request('GET', '/marketplace/inventory?q=zzznomatchzzz');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-inventory-results] h2', 'Товары не найдены');
        self::assertSelectorExists('[data-inventory-results] a[data-inventory-nav]');
        self::assertSelectorNotExists('[data-inventory-results] table');
    }

    public function testBarcodeActionReturnsToCurrentFilters(): void
    {
        $client = static::createClient();
        [$owner, $company] = $this->seedCompanyWithListing($client);
        $this->loginWithActiveCompany($client, $owner, $company);
        $listing = MarketplaceListingBuilder::aListing()->forCompany($company)
            ->withMarketplace(MarketplaceType::WILDBERRIES)->build();
        $this->em()->persist($listing);
        $this->em()->flush();
        $route = '/marketplace/inventory/'.$listing->getId().'/sync-barcode';
        $token = $this->csrfToken($client, 'marketplace_inventory_sync_barcode_single'.$listing->getId());

        $client->request('POST', $route, ['_token' => $token], server: [
            'HTTP_REFERER' => 'http://localhost/marketplace/inventory?marketplace=wildberries&barcode=missing&q=sku&page=2',
        ]);

        self::assertResponseRedirects('/marketplace/inventory?marketplace=wildberries&page=2&q=sku&barcode=missing');
    }

    /**
     * @return array{0: User, 1: Company}
     */
    private function seedCompanyWithListing(KernelBrowser $client): array
    {
        $owner = UserBuilder::aUser()
            ->withEmail('inventory-filters@example.test')
            ->build();

        $company = CompanyBuilder::aCompany()
            ->withId(self::COMPANY_ID)
            ->withOwner($owner)
            ->withName('Inventory Filters Co')
            ->build();

        $listing = MarketplaceListingBuilder::aListing()
            ->forCompany($company)
            ->withMarketplace(MarketplaceType::OZON)
            ->withMarketplaceSku('sku-filters-1')
            ->build();
        $listing->setName('Filter test listing');

        $em = $this->em();
        $em->persist($owner);
        $em->persist($company);
        $em->persist($listing);
        $em->flush();

        return [$owner, $company];
    }

    private function loginWithActiveCompany(KernelBrowser $client, User $owner, Company $company): void
    {
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());
    }
}
