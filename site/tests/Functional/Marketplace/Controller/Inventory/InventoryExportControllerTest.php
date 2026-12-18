<?php

declare(strict_types=1);

namespace App\Tests\Functional\Marketplace\Controller\Inventory;

use App\Catalog\Entity\Product;
use App\Company\Entity\Company;
use App\Marketplace\Entity\Inventory\MarketplaceInventoryCostPrice;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Entity\MarketplaceListingBarcode;
use App\Marketplace\Enum\MarketplaceType;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceListingBuilder;
use App\Tests\Support\Kernel\WebTestCaseBase;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class InventoryExportControllerTest extends WebTestCaseBase
{
    private const URL = '/marketplace/inventory/export-cost-price';

    public function testExportsTodayIncludingMissingAndExplicitZeroCosts(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $today = new \DateTimeImmutable('today');
        $product = new Product(Uuid::uuid7()->toString(), $company);
        $product->setSku('00045');
        $product->assignInternalArticle('PRD-2026-000045');
        $product->setName('Футболка');
        $this->em()->persist($product);
        $current = $this->listing($company, '001');
        $current->setProduct($product);
        $this->em()->persist(new MarketplaceListingBarcode(Uuid::uuid7()->toString(), $current, (string) $company->getId(), 'ozon', '000123'));
        $this->price($current, $today, '850.25');
        $this->price($current, $today->modify('+1 day'), '999.99');
        $this->price($this->listing($company, '002'), $today, '0.00');
        $this->price($this->listing($company, '003'), $today->modify('-2 days'), '111')->closeAt($today->modify('-1 day'));
        $this->price($this->listing($company, '004'), $today->modify('+1 day'), '222');
        $this->listing($company, '005');
        $this->em()->flush();

        $client->request('GET', '/marketplace/inventory');
        self::assertSelectorExists('.vf-table button .vf-amount');
        self::assertSelectorExists(sprintf('[data-inventory-view][data-company="%s"][data-can-write="1"]', $company->getId()));

        $client->request('GET', self::URL);
        $sheet = $this->readExport($client);
        $rows = $sheet->toArray(null, false, false);
        self::assertCount(6, $rows);
        self::assertSame(['000123', 850.25, 'Ozon', '001', '=1+2', 'Футболка', 'PRD-2026-000045', 'RUB'], array_slice($rows[1], 0, 8));
        self::assertSame($today->format('d.m.Y'), $sheet->getCell('I2')->getFormattedValue());
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());
        self::assertSame('Установлена', $rows[2][9]);
        self::assertEquals(0, $rows[2][1]);
        foreach ([3, 4, 5] as $i) {
            self::assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B'.($i + 1))->getDataType());
            self::assertEquals(0, $rows[$i][1]);
            self::assertSame([null, null, 'Не установлена'], array_slice($rows[$i], 7));
        }
    }

    public function testLinkExportsAllFilteredPagesOfActiveCompanyOnly(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $otherOwner = UserBuilder::aUser()->withIndex(2)->build();
        $this->em()->persist($otherOwner);
        $other = CompanyBuilder::aCompany()->withIndex(2)->withOwner($otherOwner)->build();
        $this->em()->persist($other);
        for ($i = 1; $i <= 31; ++$i) {
            $this->listing($company, sprintf('%03d', $i));
        }
        $this->listing($other, 'foreign');
        $this->listing($company, 'wrong-market', MarketplaceType::WILDBERRIES);
        $this->listing($company, 'other')->setName('Другой');
        $this->em()->flush();

        $page = $client->request('GET', '/marketplace/inventory', ['marketplace' => 'ozon', 'q' => ' Товар ', 'page' => 2]);
        self::assertResponseIsSuccessful();
        $client->click($page->selectLink('Экспорт XLS')->link());
        $sheet = $this->readExport($client);
        self::assertSame(32, $sheet->getHighestRow());
        self::assertSame('031', $sheet->getCell('D32')->getValue());
        self::assertSame('Товар', $sheet->getCell('F32')->getValue());
    }

    public function testEmptyExportHasHeaders(): void
    {
        $client = static::createClient();
        $this->login($client);
        $client->request('GET', self::URL);
        self::assertSame([[
            'Баркод', 'Себестоимость', 'Маркетплейс', 'SKU маркетплейса', 'Артикул продавца',
            'Наименование товара', 'Внутренний артикул товара', 'Валюта', 'Себестоимость действует с', 'Статус себестоимости',
        ]], $this->readExport($client)->toArray());
    }

    public function testAvailabilityFiltersMatchRegistryAndWorkbook(): void
    {
        $client = static::createClient();
        $company = $this->login($client);
        $today = new \DateTimeImmutable('today');
        $selected = $this->listing($company, 'missing-001');
        $this->price($selected, $today->modify('+1 day'), '10');
        $barcode = $this->listing($company, 'has-barcode');
        $this->em()->persist(new MarketplaceListingBarcode(Uuid::uuid7()->toString(), $barcode, (string) $company->getId(), 'ozon', '123'));
        $this->price($this->listing($company, 'explicit-zero'), $today, '0.00');
        $product = new Product(Uuid::uuid7()->toString(), $company);
        $product->setSku('bound-product');
        $product->setName('Товар');
        $this->em()->persist($product);
        $this->listing($company, 'bound')->setProduct($product);
        $this->listing($company, 'other-market', MarketplaceType::WILDBERRIES);
        $this->em()->flush();

        $filters = ['marketplace' => 'ozon', 'q' => 'Товар', 'cost' => 'missing', 'product' => 'missing', 'barcode' => 'missing'];
        $crawler = $client->request('GET', '/marketplace/inventory', $filters);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('[data-marketplace-inventory] h1', 'Себестоимость');
        self::assertSelectorTextContains('[data-inventory-summary]', 'Без себестоимости 1');
        self::assertSelectorExists('[data-inventory-view] [data-bs-toggle="dropdown"]');
        self::assertSelectorExists('[data-inventory-view] a[aria-label="Убрать фильтр «Себестоимость»"]');
        self::assertCount(1, $crawler->filter('tbody tr'));
        self::assertStringContainsString('missing-001', $crawler->filter('tbody tr')->text());

        $client->request('GET', self::URL, $filters);
        $sheet = $this->readExport($client);
        self::assertSame(2, $sheet->getHighestRow());
        self::assertSame('missing-001', $sheet->getCell('D2')->getValue());
        self::assertSame('Не установлена', $sheet->getCell('J2')->getValue());

        $client->request('GET', self::URL, ['cost' => 'set']);
        self::assertSame('explicit-zero', $this->readExport($client)->getCell('D2')->getValue());
    }

    private function login(KernelBrowser $client): Company
    {
        $owner = UserBuilder::aUser()->withEmail('cost-export@example.test')->build();
        $company = CompanyBuilder::aCompany()->withOwner($owner)->build();
        $this->em()->persist($owner);
        $this->em()->persist($company);
        $this->em()->flush();
        $client->loginUser($owner);
        $this->setClientSessionValue($client, 'active_company_id', $company->getId());

        return $company;
    }

    private function listing(Company $company, string $sku, MarketplaceType $market = MarketplaceType::OZON): MarketplaceListing
    {
        $listing = MarketplaceListingBuilder::aListing()->forCompany($company)->withMarketplace($market)
            ->withMarketplaceSku($sku)->withName('Товар')->withSupplierSku('=1+2')->build();
        $this->em()->persist($listing);

        return $listing;
    }

    private function price(MarketplaceListing $listing, \DateTimeImmutable $from, string $amount): MarketplaceInventoryCostPrice
    {
        $price = new MarketplaceInventoryCostPrice(Uuid::uuid7()->toString(), (string) $listing->getCompany()->getId(), $listing, $from, $amount);
        $this->em()->persist($price);

        return $price;
    }

    private function readExport(KernelBrowser $client): Worksheet
    {
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/vnd.ms-excel');
        self::assertStringContainsString('Себестоимость_'.date('Y-m-d').'.xls', rawurldecode((string) $client->getResponse()->headers->get('Content-Disposition')));
        $file = tempnam(sys_get_temp_dir(), 'cost-export-');
        self::assertNotFalse($file);
        try {
            file_put_contents($file, $client->getInternalResponse()->getContent());

            return (new Xls())->load($file)->getActiveSheet();
        } finally {
            unlink($file);
        }
    }
}
