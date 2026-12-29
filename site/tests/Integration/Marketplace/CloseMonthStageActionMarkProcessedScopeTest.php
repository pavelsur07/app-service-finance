<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace;

use App\Company\Entity\Company;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Marketplace\Application\Action\ApplyDefaultCostMappingAction;
use App\Marketplace\Application\CloseMonthStageAction;
use App\Marketplace\Application\Command\ApplyDefaultCostMappingCommand;
use App\Marketplace\Application\Command\CloseMonthStageCommand;
use App\Marketplace\Application\Command\PreflightMonthCloseCommand;
use App\Marketplace\Application\MonthClosePreflightAction;
use App\Marketplace\Entity\MarketplaceCost;
use App\Marketplace\Entity\MarketplaceCostCategory;
use App\Marketplace\Entity\MarketplaceCostPLMapping;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Entity\MarketplaceReturn;
use App\Marketplace\Entity\MarketplaceSale;
use App\Marketplace\Entity\MarketplaceSaleMapping;
use App\Marketplace\Enum\AmountSource;
use App\Marketplace\Enum\CloseStage;
use App\Marketplace\Enum\MarketplaceCostOperationType;
use App\Marketplace\Enum\MarketplaceRawFormat;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Infrastructure\Query\MarkProcessedQuery;
use App\Marketplace\Message\ReprocessCostsMessage;
use App\Marketplace\MessageHandler\ReprocessCostsMessageHandler;
use App\Marketplace\Ozon\MessageHandler\SyncOzonAccrualByDayHandler;
use App\Marketplace\Repository\MarketplaceMonthCloseRepository;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceRawDocumentBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use App\Tests\Support\Marketplace\CostProjectFixture;
use Ramsey\Uuid\Uuid;

final class CloseMonthStageActionMarkProcessedScopeTest extends IntegrationTestCase
{
    private const COMPANY_ID = '31111111-1111-1111-1111-000000000123';
    private const OWNER_ID = '32222222-2222-2222-2222-000000000123';
    private const MARKETPLACE = MarketplaceType::OZON;
    private const MARKETPLACE_VALUE = 'ozon';
    private const YEAR = 2026;
    private const MONTH = 2;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = UserBuilder::aUser()
            ->withId(self::OWNER_ID)
            ->withEmail('mark-processed-scope@example.test')
            ->build();

        $this->company = CompanyBuilder::aCompany()
            ->withId(self::COMPANY_ID)
            ->withOwner($owner)
            ->build();

        $this->em->persist($owner);
        $this->em->persist($this->company);
        CostProjectFixture::persist($this->em, $this->company, self::MARKETPLACE);
        $this->em->flush();
    }

    public function testCostsCloseMarksOnlyRowsIncludedIntoPlDocument(): void
    {
        $plCategory = $this->createPlCategory('Затраты mapped');

        $includedCategory = $this->createCostCategory('ozon_logistic_direct', 'Included');
        $withoutMappingCategory = $this->createCostCategory('ozon_storage', 'Without mapping');
        $excludedCategory = $this->createCostCategory('ozon_acquiring', 'Excluded include_in_pl=false');

        $this->createCostMapping($includedCategory, $plCategory->getId(), true);
        $this->createCostMapping($excludedCategory, $plCategory->getId(), false);

        $includedCost = $this->createCost($includedCategory, '100.00', '2026-02-10');
        $withoutMappingCost = $this->createCost($withoutMappingCategory, '200.00', '2026-02-11');
        $excludedCost = $this->createCost($excludedCategory, '300.00', '2026-02-12');

        $this->em->flush();

        // Оперативное закрытие: финальное с затратой без маппинга блокирует preflight.
        $this->closeStage(CloseStage::COSTS, preliminary: true);

        $this->assertMarked($includedCost->getId(), 'marketplace_costs', true);
        $this->assertMarked($withoutMappingCost->getId(), 'marketplace_costs', false);
        $this->assertMarked($excludedCost->getId(), 'marketplace_costs', false);
    }

    public function testCostsPreliminaryCloseSucceedsWithValidRowsOnly(): void
    {
        $plCategory = $this->createPlCategory('Затраты preliminary');
        $includedCategory = $this->createCostCategory('ozon_logistic_direct', 'Logistics');
        $this->createCostMapping($includedCategory, $plCategory->getId(), true);
        $includedCost = $this->createCost($includedCategory, '150.00', '2026-02-15');

        $this->em->flush();

        $this->closeStage(CloseStage::COSTS, preliminary: true);

        $this->assertMarked($includedCost->getId(), 'marketplace_costs', true);

        /** @var MarketplaceMonthCloseRepository $monthCloseRepository */
        $monthCloseRepository = self::getContainer()->get(MarketplaceMonthCloseRepository::class);
        $monthClose = $monthCloseRepository->findByPeriod(
            self::COMPANY_ID,
            self::MARKETPLACE,
            self::YEAR,
            self::MONTH,
        );

        self::assertNotNull($monthClose);
        self::assertTrue($monthClose->isStageLastCloseWasPreliminary(CloseStage::COSTS));
    }

    public function testOzonShipmentTimeFeeReplayClosesAsNetExpenseWithDefaultMapping(): void
    {
        $day = new \DateTimeImmutable('2026-02-10');
        $rawDoc = MarketplaceRawDocumentBuilder::aDocument()
            ->forCompany($this->company)
            ->withDocumentType(SyncOzonAccrualByDayHandler::DOCUMENT_TYPE)
            ->withApiEndpoint(MarketplaceRawFormat::OZON_ACCRUAL_BY_DAY->value)
            ->withPeriod($day, $day)
            ->build();
        $fee = static fn (int $id, string $amount): array => [
            'accrual_id' => $id,
            'date' => $day->format('Y-m-d'),
            'non_item_fee' => ['type_id' => 139, 'accrued' => ['amount' => $amount, 'currency' => 'RUB']],
        ];
        $rawDoc->setRawData([
            'accruals' => [$fee(1391, '-25.50'), $fee(1392, '5.00')],
            'service_types' => [139 => 'PenaltyFeeShipmentTimeExceeded'],
        ]);
        $this->em->persist($rawDoc);

        $plCategory = $this->createPlCategory('Прочие удержания МП');
        $plCategory->setCode('OPEX_WH_MP_DEDUCTIONS');
        $oldCategory = $this->createCostCategory('ozon_unknown_139', 'Неразобранная услуга Ozon');
        $charge = $this->createCost($oldCategory, '25.50', '2026-02-10');
        $charge->setRawDocumentId($rawDoc->getId());
        $charge->setExternalId('ozon-accrual-1391-non-item-type-139');
        $storno = $this->createCost($oldCategory, '5.00', '2026-02-10');
        $storno->setRawDocumentId($rawDoc->getId());
        $storno->setExternalId('ozon-accrual-1392-non-item-type-139');
        $storno->setOperationType(MarketplaceCostOperationType::STORNO);
        $this->em->flush();

        /** @var ReprocessCostsMessageHandler $handler */
        $handler = self::getContainer()->get(ReprocessCostsMessageHandler::class);
        $message = new ReprocessCostsMessage(self::COMPANY_ID, $rawDoc->getId());
        $readCosts = fn (): array => $this->connection->fetchAllNumeric(
            'SELECT c.external_id, t.code, c.operation_type, c.amount
             FROM marketplace_costs c JOIN marketplace_cost_categories t ON t.id = c.category_id
             WHERE c.company_id = ? AND c.raw_document_id = ? ORDER BY c.external_id',
            [self::COMPANY_ID, $rawDoc->getId()],
        );

        ($handler)($message);
        $expected = [
            ['ozon-accrual-1391-non-item-type-139', 'ozon_shipment_time_fee', 'charge', '25.50'],
            ['ozon-accrual-1392-non-item-type-139', 'ozon_shipment_time_fee', 'storno', '5.00'],
        ];
        self::assertSame($expected, $readCosts());
        ($handler)($message);
        self::assertSame($expected, $readCosts());

        /** @var ApplyDefaultCostMappingAction $applyMapping */
        $applyMapping = self::getContainer()->get(ApplyDefaultCostMappingAction::class);
        ($applyMapping)(new ApplyDefaultCostMappingCommand(self::COMPANY_ID, self::MARKETPLACE_VALUE, self::OWNER_ID, partial: true));
        $this->closeStage(CloseStage::COSTS, preliminary: true);

        self::assertSame(2, (int) $this->connection->fetchOne(
            'SELECT COUNT(document_id) FROM marketplace_costs WHERE company_id = ? AND raw_document_id = ?',
            [self::COMPANY_ID, $rawDoc->getId()],
        ));
        self::assertSame('-20.50', $this->connection->fetchOne(
            'SELECT SUM(o.amount) FROM document_operations o JOIN documents d ON d.id = o.document_id
             WHERE d.company_id = ? AND o.category_id = ?',
            [self::COMPANY_ID, $plCategory->getId()],
        ));
    }

    public function testMarkCostsDoesNotMarkRowsWithoutMapping(): void
    {
        $plCategory = $this->createPlCategory('Mapped for direct mark');
        $mappedCategory = $this->createCostCategory('mapped_direct', 'Mapped direct');
        $unmappedCategory = $this->createCostCategory('unmapped_direct', 'Unmapped direct');
        $this->createCostMapping($mappedCategory, $plCategory->getId(), true);

        $mappedCost = $this->createCost($mappedCategory, '110.00', '2026-02-05');
        $unmappedCost = $this->createCost($unmappedCategory, '220.00', '2026-02-06');
        $this->em->flush();

        /** @var MarkProcessedQuery $markProcessedQuery */
        $markProcessedQuery = self::getContainer()->get(MarkProcessedQuery::class);
        $markProcessedQuery->markCosts(
            self::COMPANY_ID,
            self::MARKETPLACE_VALUE,
            $this->createDocumentId(),
            '2026-02-01',
            '2026-02-28',
            false,
        );

        $this->assertMarked($mappedCost->getId(), 'marketplace_costs', true);
        $this->assertMarked($unmappedCost->getId(), 'marketplace_costs', false);
    }

    public function testMarkCostsDoesNotMarkRowsWithIncludeInPlFalse(): void
    {
        $plCategory = $this->createPlCategory('Include in PL switch');
        $includedCategory = $this->createCostCategory('mapped_true_direct', 'Mapped true direct');
        $excludedCategory = $this->createCostCategory('mapped_false_direct', 'Mapped false direct');
        $this->createCostMapping($includedCategory, $plCategory->getId(), true);
        $this->createCostMapping($excludedCategory, $plCategory->getId(), false);

        $includedCost = $this->createCost($includedCategory, '330.00', '2026-02-07');
        $excludedCost = $this->createCost($excludedCategory, '440.00', '2026-02-08');
        $this->em->flush();

        /** @var MarkProcessedQuery $markProcessedQuery */
        $markProcessedQuery = self::getContainer()->get(MarkProcessedQuery::class);
        $markProcessedQuery->markCosts(
            self::COMPANY_ID,
            self::MARKETPLACE_VALUE,
            $this->createDocumentId(),
            '2026-02-01',
            '2026-02-28',
            false,
        );

        $this->assertMarked($includedCost->getId(), 'marketplace_costs', true);
        $this->assertMarked($excludedCost->getId(), 'marketplace_costs', false);
    }

    public function testOzonOtherServiceBlocksFinalClose(): void
    {
        $plCategory = $this->createPlCategory('Other service blocked');
        $otherService = $this->createCostCategory('ozon_other_service', 'Other service');
        $this->createCostMapping($otherService, $plCategory->getId(), true);
        $this->createCost($otherService, '500.00', '2026-02-14');
        $this->em->flush();

        /** @var MonthClosePreflightAction $preflight */
        $preflight = self::getContainer()->get(MonthClosePreflightAction::class);
        $preflightResult = $preflight(new PreflightMonthCloseCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: CloseStage::COSTS,
        ));
        self::assertFalse($preflightResult->canClose());

        $this->expectCloseStageException(CloseStage::COSTS, preliminary: false);

        /** @var MarketplaceMonthCloseRepository $monthCloseRepository */
        $monthCloseRepository = self::getContainer()->get(MarketplaceMonthCloseRepository::class);
        $monthClose = $monthCloseRepository->findByPeriod(
            self::COMPANY_ID,
            self::MARKETPLACE,
            self::YEAR,
            self::MONTH,
        );
        if (null !== $monthClose) {
            self::assertFalse($monthClose->isStageClosed(CloseStage::COSTS));
            self::assertSame([], $monthClose->getStagePLDocumentIds(CloseStage::COSTS));
        }
    }

    /**
     * Перед оперативным закрытием легаси-корзина — только предупреждение:
     * закрытие проходит, а её строки в документ не входят и не помечаются.
     */
    public function testOzonOtherServiceIsLeftOutOfPreliminaryClose(): void
    {
        $plCategory = $this->createPlCategory('Other service preliminary');
        $otherService = $this->createCostCategory('ozon_other_service', 'Other service');
        $this->createCostMapping($otherService, $plCategory->getId(), true);
        $otherServiceCost = $this->createCost($otherService, '500.00', '2026-02-14');

        $logistics = $this->createCostCategory('ozon_logistic_direct', 'Logistics');
        $this->createCostMapping($logistics, $plCategory->getId(), true);
        $logisticsCost = $this->createCost($logistics, '150.00', '2026-02-15');
        $this->em->flush();

        $this->closeStage(CloseStage::COSTS, preliminary: true);

        $this->assertMarked($logisticsCost->getId(), 'marketplace_costs', true);
        $this->assertMarked($otherServiceCost->getId(), 'marketplace_costs', false);
    }

    /**
     * Неизвестная услуга by-day, даже замапленная, в оперативный ОПиУ не входит —
     * как и легаси-корзина: preflight считает её нераспознанной.
     */
    public function testOzonUnknownServiceIsLeftOutOfPreliminaryClose(): void
    {
        $plCategory = $this->createPlCategory('Unknown service preliminary');
        $unknown = $this->createCostCategory('ozon_unknown_555', 'Неразобранная услуга Ozon: NewService');
        $this->createCostMapping($unknown, $plCategory->getId(), true);
        $unknownCost = $this->createCost($unknown, '500.00', '2026-02-14');

        $logistics = $this->createCostCategory('ozon_logistic_direct', 'Logistics');
        $this->createCostMapping($logistics, $plCategory->getId(), true);
        $logisticsCost = $this->createCost($logistics, '150.00', '2026-02-15');
        $this->em->flush();

        $this->closeStage(CloseStage::COSTS, preliminary: true);

        $this->assertMarked($logisticsCost->getId(), 'marketplace_costs', true);
        $this->assertMarked($unknownCost->getId(), 'marketplace_costs', false);
    }

    public function testFinalCloseMarksIncludedButNotExcludedRows(): void
    {
        $plCategory = $this->createPlCategory('Затраты final scope');
        $includedCategory = $this->createCostCategory('ozon_logistic_direct', 'Included');
        $excludedCategory = $this->createCostCategory('ozon_acquiring', 'Excluded include_in_pl=false');
        $this->createCostMapping($includedCategory, $plCategory->getId(), true);
        $this->createCostMapping($excludedCategory, $plCategory->getId(), false);

        $includedCost = $this->createCost($includedCategory, '100.00', '2026-02-10');
        $excludedCost = $this->createCost($excludedCategory, '300.00', '2026-02-12');
        $this->em->flush();

        $this->closeStage(CloseStage::COSTS, preliminary: false);

        $this->assertMarked($includedCost->getId(), 'marketplace_costs', true);
        $this->assertMarked($excludedCost->getId(), 'marketplace_costs', false);
    }

    public function testSalesPreliminaryCloseBlocksAndDoesNotMarkRowsWithoutCostPrice(): void
    {
        $plCategory = $this->createPlCategory('Sale cost price');
        $this->createSaleMapping($plCategory, AmountSource::SALE_GROSS);

        $listing = $this->createListing('SKU-SALE-1');
        $saleWithCost = $this->createSale($listing, '120.00', '2026-02-10', '600.00');
        $saleWithoutCost = $this->createSale($listing, null, '2026-02-11', '700.00');

        $this->em->flush();

        $this->expectCloseStageException(CloseStage::SALES_RETURNS, preliminary: true);

        $this->assertMarked($saleWithCost->getId(), 'marketplace_sales', false);
        $this->assertMarked($saleWithoutCost->getId(), 'marketplace_sales', false);
    }

    public function testReturnsPreliminaryCloseBlocksAndDoesNotMarkRowsWithoutCostPrice(): void
    {
        $plCategory = $this->createPlCategory('Return cost price');
        $this->createSaleMapping($plCategory, AmountSource::RETURN_COST_PRICE);

        $listing = $this->createListing('SKU-RET-1');
        $returnWithCost = $this->createReturn($listing, '30.00', '2026-02-20', '100.00');
        $returnWithoutCost = $this->createReturn($listing, null, '2026-02-21', '120.00');

        $this->em->flush();

        $this->expectCloseStageException(CloseStage::SALES_RETURNS, preliminary: true);

        $this->assertMarked($returnWithCost->getId(), 'marketplace_returns', false);
        $this->assertMarked($returnWithoutCost->getId(), 'marketplace_returns', false);
    }

    public function testFinalCloseWithValidDataStillMarksRowsAsProcessed(): void
    {
        $plCategory = $this->createPlCategory('Final close costs');
        $category = $this->createCostCategory('ozon_storage', 'Final close cost');
        $this->createCostMapping($category, $plCategory->getId(), true);

        $costA = $this->createCost($category, '400.00', '2026-02-10');
        $costB = $this->createCost($category, '600.00', '2026-02-12');

        $this->em->flush();

        $this->closeStage(CloseStage::COSTS, preliminary: false);

        $this->assertMarked($costA->getId(), 'marketplace_costs', true);
        $this->assertMarked($costB->getId(), 'marketplace_costs', true);
    }

    private function closeStage(CloseStage $stage, bool $preliminary): void
    {
        /** @var CloseMonthStageAction $action */
        $action = self::getContainer()->get(CloseMonthStageAction::class);

        ($action)(new CloseMonthStageCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: $stage->value,
            actorUserId: self::OWNER_ID,
            preliminary: $preliminary,
        ));

        $this->em->clear();
    }

    private function expectCloseStageException(CloseStage $stage, bool $preliminary): void
    {
        try {
            $this->closeStage($stage, $preliminary);
            self::fail('Expected DomainException for blocking preflight error.');
        } catch (\DomainException) {
            // expected
        }
    }

    private function createDocumentId(): string
    {
        $document = new Document(Uuid::uuid4()->toString(), $this->company);
        $this->em->persist($document);
        $this->em->flush();

        return (string) $document->getId();
    }

    private function createPlCategory(string $name): PLCategory
    {
        $plCategory = new PLCategory(Uuid::uuid4()->toString(), $this->company);
        $plCategory->setName($name);
        $plCategory->setFlow(PLFlow::EXPENSE);
        $this->em->persist($plCategory);

        return $plCategory;
    }

    private function createListing(string $sku): MarketplaceListing
    {
        $listing = new MarketplaceListing(
            Uuid::uuid4()->toString(),
            $this->company,
            null,
            self::MARKETPLACE,
        );
        $listing->setMarketplaceSku($sku);
        $listing->setPrice('1000.00');
        $this->em->persist($listing);

        return $listing;
    }

    private function createSaleMapping(PLCategory $plCategory, AmountSource $amountSource): void
    {
        $mapping = new MarketplaceSaleMapping(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
            $amountSource,
            $plCategory,
        );
        $this->em->persist($mapping);
    }

    private function createSale(
        MarketplaceListing $listing,
        ?string $costPrice,
        string $saleDate,
        string $totalRevenue,
    ): MarketplaceSale {
        $sale = new MarketplaceSale(
            Uuid::uuid4()->toString(),
            $this->company,
            $listing,
            self::MARKETPLACE,
        );
        $sale->setExternalOrderId('sale-'.Uuid::uuid4()->toString());
        $sale->setSaleDate(new \DateTimeImmutable($saleDate));
        $sale->setQuantity(1);
        $sale->setPricePerUnit($totalRevenue);
        $sale->setTotalRevenue($totalRevenue);
        $sale->setCostPrice($costPrice);
        $this->em->persist($sale);

        return $sale;
    }

    private function createReturn(
        MarketplaceListing $listing,
        ?string $costPrice,
        string $returnDate,
        string $refundAmount,
    ): MarketplaceReturn {
        $return = new MarketplaceReturn(
            Uuid::uuid4()->toString(),
            $this->company,
            $listing,
            self::MARKETPLACE,
        );
        $return->setExternalReturnId('return-'.Uuid::uuid4()->toString());
        $return->setReturnDate(new \DateTimeImmutable($returnDate));
        $return->setQuantity(1);
        $return->setRefundAmount($refundAmount);
        $return->setCostPrice($costPrice);
        $this->em->persist($return);

        return $return;
    }

    private function createCostCategory(string $code, string $name): MarketplaceCostCategory
    {
        $category = new MarketplaceCostCategory(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
        );
        $category->setCode($code);
        $category->setName($name);
        $this->em->persist($category);

        return $category;
    }

    private function createCostMapping(MarketplaceCostCategory $category, ?string $plCategoryId, bool $includeInPl): void
    {
        $mapping = new MarketplaceCostPLMapping(
            Uuid::uuid4()->toString(),
            self::COMPANY_ID,
            $category,
            $plCategoryId,
            $includeInPl,
        );
        $this->em->persist($mapping);
    }

    private function createCost(MarketplaceCostCategory $category, string $amount, string $costDate): MarketplaceCost
    {
        $cost = new MarketplaceCost(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
            $category,
        );
        $cost->setAmount($amount);
        $cost->setCostDate(new \DateTimeImmutable($costDate));
        $cost->setOperationType(MarketplaceCostOperationType::CHARGE);
        $cost->setExternalId('cost-'.Uuid::uuid4()->toString());
        $this->em->persist($cost);

        return $cost;
    }

    private function assertMarked(string $id, string $table, bool $expectedMarked): void
    {
        $documentId = $this->em->getConnection()->fetchOne(
            sprintf('SELECT document_id FROM %s WHERE id = :id', $table),
            ['id' => $id],
        );

        if ($expectedMarked) {
            self::assertNotFalse($documentId);
            self::assertNotNull($documentId);

            return;
        }

        self::assertNull($documentId);
    }
}
