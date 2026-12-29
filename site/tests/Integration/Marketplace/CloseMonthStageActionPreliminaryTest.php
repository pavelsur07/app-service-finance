<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace;

use App\Company\Entity\Company;
use App\Finance\Entity\Document;
use App\Finance\Entity\PLCategory;
use App\Finance\Enum\PLFlow;
use App\Marketplace\Application\CloseMonthStageAction;
use App\Marketplace\Application\Command\CloseMonthStageCommand;
use App\Marketplace\Application\Command\ReopenMonthStageCommand;
use App\Marketplace\Application\ReopenMonthStageAction;
use App\Marketplace\Entity\MarketplaceCost;
use App\Marketplace\Entity\MarketplaceCostCategory;
use App\Marketplace\Entity\MarketplaceCostPLMapping;
use App\Marketplace\Entity\MarketplaceListing;
use App\Marketplace\Entity\MarketplaceMonthClose;
use App\Marketplace\Entity\MarketplaceSale;
use App\Marketplace\Entity\MarketplaceSaleMapping;
use App\Marketplace\Enum\AmountSource;
use App\Marketplace\Enum\CloseStage;
use App\Marketplace\Enum\MarketplaceCostOperationType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Repository\MarketplaceMonthCloseRepository;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use App\Tests\Support\Marketplace\CostProjectFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/**
 * Проверяет поведение флага CloseMonthStageCommand::preliminary:
 *  - префикс «[Оперативное закрытие …]» в comment у каждой DocumentOperation
 *  - per-stage флаг settings.last_close_was_preliminary[stage]
 *    и settings.preliminary_calculated_at[stage] в MarketplaceMonthClose
 *  - сброс флага при финальном закрытии (только для соответствующего этапа)
 *  - default-поведение (preliminary=false) идентично прежнему флоу
 */
final class CloseMonthStageActionPreliminaryTest extends IntegrationTestCase
{
    private const COMPANY_ID = '11111111-1111-1111-1111-000000000099';
    private const OWNER_ID = '22222222-2222-2222-2222-000000000099';
    private const MARKETPLACE = MarketplaceType::OZON;
    private const MARKETPLACE_VALUE = 'ozon';
    private const YEAR = 2026;
    private const MONTH = 2;

    private Company $company;

    public static function emptyEntriesModesProvider(): array
    {
        return [
            'final-close' => [false],
            'preliminary-close' => [true],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $owner = UserBuilder::aUser()
            ->withId(self::OWNER_ID)
            ->withEmail('preliminary-owner@example.test')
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

    #[DataProvider('emptyEntriesModesProvider')]
    public function testMissingSellerProjectBlocksCostsBeforeWriting(bool $preliminary): void
    {
        $this->seedCostsForCosts();
        $this->em->getConnection()->executeStatement('UPDATE marketplace_connections SET settings = NULL WHERE company_id = ?', [self::COMPANY_ID]);
        try {
            $this->closeCosts($preliminary);
            self::fail('Закрытие без направления прошло');
        } catch (\DomainException $e) {
            self::assertStringContainsString('направление', $e->getMessage());
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM documents WHERE company_id = ?', [self::COMPANY_ID]));
    }

    public function testRecoveryPreviewSeparatesMissingProjectAndUnlinkedStorno(): void
    {
        $this->seedCostsForCosts();
        $this->closeCosts();
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE documents SET project_direction_id = NULL WHERE company_id = ?', [self::COMPANY_ID]);
        $db->executeStatement('UPDATE document_operations SET project_direction_id = NULL WHERE document_id IN (SELECT id FROM documents WHERE company_id = ?)', [self::COMPANY_ID]);
        $db->executeStatement("UPDATE marketplace_costs SET document_id = NULL, operation_type = 'storno' WHERE company_id = ? AND amount = 500", [self::COMPANY_ID]);

        $sql = file_get_contents(__DIR__.'/../../../tools/marketplace-cost-preview.sql');
        self::assertIsString($sql);
        $params = ['company_id' => self::COMPANY_ID, 'marketplace' => 'ozon', 'year' => self::YEAR];
        $rows = $db->fetchAllAssociative($sql, $params);
        self::assertCount(1, $rows);
        self::assertSame('1500.00', $rows[0]['without_project']);
        self::assertSame('1000.00', $rows[0]['linked']);
        self::assertSame('-500.00', $rows[0]['unlinked']);
        self::assertSame('review', $rows[0]['links']);
        self::assertSame($rows, $db->fetchAllAssociative($sql, $params));
        self::assertSame([], $db->fetchAllAssociative($sql, ['company_id' => Uuid::uuid7()->toString()] + $params));
        self::assertSame([], $db->fetchAllAssociative($sql, ['marketplace' => 'wildberries'] + $params));
        self::assertSame([], $db->fetchAllAssociative($sql, ['year' => 2025] + $params));
    }

    public function testRecoveryPreviewChecksClosedDocumentReference(): void
    {
        $this->seedCostsForCosts();
        $this->closeCosts();
        $db = $this->em->getConnection();
        $sql = file_get_contents(__DIR__.'/../../../tools/marketplace-cost-preview.sql');
        self::assertIsString($sql);
        $params = ['company_id' => self::COMPANY_ID, 'marketplace' => 'ozon', 'year' => self::YEAR];
        $row = $db->fetchAssociative($sql, $params);
        self::assertIsArray($row);
        self::assertSame('matched', $row['links']);
        self::assertTrue($row['configured']);
        self::assertSame(0, (int) $row['missing_rows']);
        $db->executeStatement("UPDATE marketplace_month_closes SET stage_costs_pl_document_ids = '[]' WHERE company_id = ?", [self::COMPANY_ID]);
        $after = $db->fetchAssociative($sql, $params);
        self::assertIsArray($after);
        self::assertSame('review', $after['links']);
    }

    public function testRecoveryPreviewFlagsStaleReferencesAfterReopen(): void
    {
        $this->seedCostsForCosts();
        $this->closeCosts();
        $this->reopenCosts();
        $db = $this->em->getConnection();
        $db->executeStatement('UPDATE marketplace_month_closes SET stage_costs_pl_document_ids = ? WHERE company_id = ?', [json_encode([Uuid::uuid7()->toString()], \JSON_THROW_ON_ERROR), self::COMPANY_ID]);
        $sql = file_get_contents(__DIR__.'/../../../tools/marketplace-cost-preview.sql');
        self::assertIsString($sql);
        $row = $db->fetchAssociative($sql, ['company_id' => self::COMPANY_ID, 'marketplace' => 'ozon', 'year' => self::YEAR]);
        self::assertIsArray($row);
        self::assertSame('review', $row['links']);
    }

    public function testPreliminaryFlagAddsMarkerToEachOperationComment(): void
    {
        $this->seedCostsForCosts();

        $this->closeCosts(preliminary: true);

        $conn = $this->em->getConnection();

        $documentRows = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM documents WHERE company_id = :c',
            ['c' => self::COMPANY_ID],
        );
        self::assertSame(1, $documentRows, 'PLDocument должен быть создан при предзакрытии.');

        $operationComments = $conn->fetchFirstColumn(
            'SELECT dop.comment
               FROM document_operations dop
               JOIN documents d ON d.id = dop.document_id
              WHERE d.company_id = :c',
            ['c' => self::COMPANY_ID],
        );

        self::assertNotEmpty($operationComments, 'У документа должны быть операции.');
        foreach ($operationComments as $comment) {
            self::assertIsString($comment);
            self::assertStringStartsWith(
                '[Оперативное закрытие ',
                (string) $comment,
                'Каждая операция должна иметь префикс предзакрытия.',
            );
        }
    }

    public function testPreliminaryFlagSetsSettingsFlag(): void
    {
        $this->seedCostsForCosts();

        $this->closeCosts(preliminary: true);

        $monthClose = $this->reloadMonthClose();
        self::assertNotNull($monthClose);

        $settings = $monthClose->getSettings();
        self::assertIsArray($settings);
        self::assertIsArray($settings['last_close_was_preliminary'] ?? null);
        self::assertTrue(
            $settings['last_close_was_preliminary'][CloseStage::COSTS->value] ?? false,
            'Per-stage флаг last_close_was_preliminary[costs] должен быть true.',
        );

        $calculatedAt = $settings['preliminary_calculated_at'][CloseStage::COSTS->value] ?? null;
        self::assertIsString($calculatedAt);
        self::assertNotFalse(
            \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $calculatedAt),
            'preliminary_calculated_at[costs] должен быть валидным ISO-таймстемпом.',
        );
    }

    /**
     * Регрессия: предварительное закрытие одного этапа НЕ должно
     * выставлять preliminary-флаг соседнего этапа того же месяца.
     * Иначе при следующем rebuild финально закрытый этап будет ошибочно
     * переоткрыт (см. P1-комментарий в PR #1673).
     */
    public function testPreliminaryFlagIsScopedToTheClosedStageOnly(): void
    {
        $this->seedCostsForCosts();

        $this->closeCosts(preliminary: true);

        $monthClose = $this->reloadMonthClose();
        self::assertNotNull($monthClose);

        self::assertTrue(
            $monthClose->isStageLastCloseWasPreliminary(CloseStage::COSTS),
            'Этап COSTS должен иметь per-stage preliminary-флаг = true.',
        );
        self::assertFalse(
            $monthClose->isStageLastCloseWasPreliminary(CloseStage::SALES_RETURNS),
            'Этап SALES_RETURNS не закрывался — его preliminary-флаг должен оставаться false.',
        );
    }

    public function testFinalCloseResetsPreliminaryFlag(): void
    {
        $this->seedCostsForCosts();

        // 1. Предварительное закрытие
        $this->closeCosts(preliminary: true);
        $afterPreliminary = $this->reloadMonthClose();
        self::assertNotNull($afterPreliminary);
        self::assertTrue($afterPreliminary->isStageLastCloseWasPreliminary(CloseStage::COSTS));

        // 2. Переоткрытие (та же стандартная процедура, что у финансиста)
        $this->reopenCosts();

        // 3. Финальное закрытие
        $this->closeCosts(preliminary: false);

        $finalMonthClose = $this->reloadMonthClose();
        self::assertNotNull($finalMonthClose);
        self::assertFalse(
            $finalMonthClose->isStageLastCloseWasPreliminary(CloseStage::COSTS),
            'После финального закрытия флаг этапа COSTS должен быть сброшен.',
        );

        self::assertNull(
            $finalMonthClose->getStagePreliminaryCalculatedAt(CloseStage::COSTS),
            'preliminary_calculated_at[costs] должен быть null после финального закрытия.',
        );

        $conn = $this->em->getConnection();
        $operationComments = $conn->fetchFirstColumn(
            'SELECT dop.comment
               FROM document_operations dop
               JOIN documents d ON d.id = dop.document_id
              WHERE d.company_id = :c',
            ['c' => self::COMPANY_ID],
        );

        self::assertNotEmpty($operationComments);
        foreach ($operationComments as $comment) {
            self::assertStringNotContainsString(
                '[Оперативное закрытие',
                (string) $comment,
                'У финальных операций не должно быть префикса.',
            );
        }
    }

    public function testDefaultIsFinalClose(): void
    {
        $this->seedCostsForCosts();

        $this->closeCosts(); // без флага → preliminary=false по дефолту

        $monthClose = $this->reloadMonthClose();
        self::assertNotNull($monthClose);
        self::assertFalse($monthClose->isStageLastCloseWasPreliminary(CloseStage::COSTS));

        $conn = $this->em->getConnection();
        $operationComments = $conn->fetchFirstColumn(
            'SELECT dop.comment
               FROM document_operations dop
               JOIN documents d ON d.id = dop.document_id
              WHERE d.company_id = :c',
            ['c' => self::COMPANY_ID],
        );

        self::assertNotEmpty($operationComments);
        foreach ($operationComments as $comment) {
            self::assertStringNotContainsString(
                '[Оперативное закрытие',
                (string) $comment,
                'Default-флоу должен закрывать без префикса.',
            );
        }
    }

    /**
     * Регрессия: даже если preflight не блокирует (warning-only),
     * этап не должен закрываться при пустом наборе PL-entries.
     */
    #[DataProvider('emptyEntriesModesProvider')]
    public function testCloseCostsThrowsWhenEntriesAreEmptyEvenIfPreflightAllowsClose(bool $preliminary): void
    {
        /** @var CloseMonthStageAction $action */
        $action = self::getContainer()->get(CloseMonthStageAction::class);

        $command = new CloseMonthStageCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: CloseStage::COSTS->value,
            actorUserId: self::OWNER_ID,
            preliminary: $preliminary,
        );

        $caught = null;
        try {
            ($action)($command);
        } catch (\DomainException $e) {
            $caught = $e;
        }

        self::assertNotNull($caught, 'CloseMonthStageAction должен бросать DomainException при пустых entries.');
        self::assertStringContainsString('нет строк для создания документа ОПиУ', $caught->getMessage());

        $conn = $this->em->getConnection();

        $documentRows = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM documents WHERE company_id = :c',
            ['c' => self::COMPANY_ID],
        );
        self::assertSame(0, $documentRows, 'PLDocument не должен создаваться при пустом наборе entries.');

        $processedCosts = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM marketplace_costs WHERE company_id = :c AND document_id IS NOT NULL',
            ['c' => self::COMPANY_ID],
        );
        self::assertSame(0, $processedCosts, 'markProcessed не должен выставлять document_id при пустом наборе entries.');

        $monthCloseRows = (int) $conn->fetchOne(
            'SELECT COUNT(*) FROM marketplace_month_closes WHERE company_id = :c',
            ['c' => self::COMPANY_ID],
        );
        self::assertSame(0, $monthCloseRows, 'Этап не должен переходить в CLOSED при пустом наборе entries.');
    }

    /**
     * Любая preflight-ошибка блокирует preliminary-закрытие — soft-режим удалён.
     * Тест использует сценарий costs_already_processed как представительный кейс.
     */
    public function testPreliminaryCloseBlocksOnAnyPreflightError(): void
    {
        $plCategory = new PLCategory(Uuid::uuid4()->toString(), $this->company);
        $plCategory->setName('Логистика блок');
        $plCategory->setFlow(PLFlow::EXPENSE);
        $this->em->persist($plCategory);

        $costCategory = new MarketplaceCostCategory(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
        );
        $costCategory->setCode('ozon_logistic_block');
        $costCategory->setName('Логистика блок');
        $this->em->persist($costCategory);

        $mapping = new MarketplaceCostPLMapping(
            Uuid::uuid4()->toString(),
            self::COMPANY_ID,
            $costCategory,
            $plCategory->getId(),
            true,
        );
        $this->em->persist($mapping);

        $cost = $this->createCost($costCategory, '500.00', MarketplaceCostOperationType::CHARGE, '2026-02-10');
        $this->em->flush();

        // Вручную проставляем document_id — симулируем уже обработанную затрату
        $this->em->getConnection()->executeStatement(
            'UPDATE marketplace_costs SET document_id = :docId WHERE id = :id',
            ['docId' => $this->createDocumentId(), 'id' => $cost->getId()],
        );
        $this->em->clear();

        $action = self::getContainer()->get(CloseMonthStageAction::class);
        $command = new CloseMonthStageCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: CloseStage::COSTS->value,
            actorUserId: self::OWNER_ID,
            preliminary: true,
        );

        $this->expectException(\DomainException::class);
        ($action)($command);
    }

    /**
     * Финальное закрытие по-прежнему блокируется на sales_without_cost.
     */
    public function testFinalCloseUnchangedStillBlocksOnSalesWithoutCost(): void
    {
        $plCategory = new PLCategory(Uuid::uuid4()->toString(), $this->company);
        $plCategory->setName('Себестоимость регрессия');
        $plCategory->setFlow(PLFlow::EXPENSE);
        $this->em->persist($plCategory);

        $listing = new MarketplaceListing(
            Uuid::uuid4()->toString(),
            $this->company,
            null,
            self::MARKETPLACE,
        );
        $listing->setMarketplaceSku('SKU-REGRESSION-1');
        $listing->setPrice('1000.00');
        $this->em->persist($listing);

        $mapping = new MarketplaceSaleMapping(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
            AmountSource::SALE_COST_PRICE,
            $plCategory,
        );
        $this->em->persist($mapping);

        // Продажа без себестоимости — в финальном режиме блокирует
        $this->createSaleEntity($listing, null, '2026-02-10');

        $this->em->flush();
        $this->em->clear();

        $action = self::getContainer()->get(CloseMonthStageAction::class);
        $command = new CloseMonthStageCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: CloseStage::SALES_RETURNS->value,
            actorUserId: self::OWNER_ID,
            preliminary: false,
        );

        $this->expectException(\DomainException::class);
        ($action)($command);
    }

    // --- helpers ---

    private function createSaleEntity(
        MarketplaceListing $listing,
        ?string $costPrice,
        string $date,
    ): MarketplaceSale {
        return $this->createSaleEntityWithRevenue($listing, $costPrice, $date, '500.00');
    }

    private function createDocumentId(): string
    {
        $document = new Document(Uuid::uuid4()->toString(), $this->company);
        $this->em->persist($document);
        $this->em->flush();

        return (string) $document->getId();
    }

    private function createSaleEntityWithRevenue(
        MarketplaceListing $listing,
        ?string $costPrice,
        string $date,
        string $totalRevenue,
    ): MarketplaceSale {
        $sale = new MarketplaceSale(
            Uuid::uuid4()->toString(),
            $this->company,
            $listing,
            self::MARKETPLACE,
        );
        $sale->setExternalOrderId('ext-'.Uuid::uuid4()->toString());
        $sale->setSaleDate(new \DateTimeImmutable($date));
        $sale->setQuantity(1);
        $sale->setPricePerUnit($totalRevenue);
        $sale->setTotalRevenue($totalRevenue);
        if (null !== $costPrice) {
            $sale->setCostPrice($costPrice);
        }
        $this->em->persist($sale);

        return $sale;
    }

    private function seedCostsForCosts(): void
    {
        $plCategory = new PLCategory(Uuid::uuid4()->toString(), $this->company);
        $plCategory->setName('Логистика Ozon');
        $plCategory->setFlow(PLFlow::EXPENSE);
        $this->em->persist($plCategory);

        $costCategory = new MarketplaceCostCategory(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
        );
        $costCategory->setCode('ozon_logistic_direct');
        $costCategory->setName('Логистика до покупателя');
        $this->em->persist($costCategory);

        $mapping = new MarketplaceCostPLMapping(
            Uuid::uuid4()->toString(),
            self::COMPANY_ID,
            $costCategory,
            $plCategory->getId(),
            true,
        );
        $this->em->persist($mapping);

        $this->createCost($costCategory, '1000.00', MarketplaceCostOperationType::CHARGE, '2026-02-10');
        $this->createCost($costCategory, '500.00', MarketplaceCostOperationType::CHARGE, '2026-02-20');

        $this->em->flush();
        $this->em->clear();
    }

    private function closeCosts(bool $preliminary = false): void
    {
        /** @var CloseMonthStageAction $action */
        $action = self::getContainer()->get(CloseMonthStageAction::class);

        $command = new CloseMonthStageCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: CloseStage::COSTS->value,
            actorUserId: self::OWNER_ID,
            preliminary: $preliminary,
        );

        ($action)($command);

        $this->em->clear();
    }

    private function reopenCosts(): void
    {
        /** @var ReopenMonthStageAction $action */
        $action = self::getContainer()->get(ReopenMonthStageAction::class);

        ($action)(new ReopenMonthStageCommand(
            companyId: self::COMPANY_ID,
            marketplace: self::MARKETPLACE_VALUE,
            year: self::YEAR,
            month: self::MONTH,
            stage: CloseStage::COSTS,
        ));

        $this->em->clear();
    }

    private function reloadMonthClose(): ?MarketplaceMonthClose
    {
        /** @var MarketplaceMonthCloseRepository $repo */
        $repo = self::getContainer()->get(MarketplaceMonthCloseRepository::class);

        return $repo->findByPeriod(
            self::COMPANY_ID,
            self::MARKETPLACE,
            self::YEAR,
            self::MONTH,
        );
    }

    private function createCost(
        MarketplaceCostCategory $category,
        string $amount,
        MarketplaceCostOperationType $operationType,
        string $costDate,
    ): MarketplaceCost {
        $cost = new MarketplaceCost(
            Uuid::uuid4()->toString(),
            $this->company,
            self::MARKETPLACE,
            $category,
        );
        $cost->setAmount($amount);
        $cost->setCostDate(new \DateTimeImmutable($costDate));
        $cost->setOperationType($operationType);
        $cost->setExternalId('ext-'.Uuid::uuid4()->toString());
        $this->em->persist($cost);

        return $cost;
    }
}
