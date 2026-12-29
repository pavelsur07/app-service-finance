<?php

declare(strict_types=1);

namespace App\Tests\Integration\Marketplace;

use App\Company\Entity\Company;
use App\Finance\Entity\Document;
use App\Marketplace\Application\Command\PreflightMonthCloseCommand;
use App\Marketplace\Application\DTO\PreflightCheck;
use App\Marketplace\Application\DTO\PreflightResult;
use App\Marketplace\Application\MonthClosePreflightAction;
use App\Marketplace\Entity\MarketplaceCost;
use App\Marketplace\Entity\MarketplaceCostCategory;
use App\Marketplace\Entity\MarketplaceCostPLMapping;
use App\Marketplace\Enum\CloseStage;
use App\Marketplace\Enum\MarketplaceCostOperationType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Infrastructure\Query\UnprocessedCostsQuery;
use App\Tests\Builders\Company\CompanyBuilder;
use App\Tests\Builders\Company\UserBuilder;
use App\Tests\Builders\Marketplace\MarketplaceFinancialReportSyncStatusBuilder;
use App\Tests\Support\Kernel\IntegrationTestCase;
use App\Tests\Support\Marketplace\CostProjectFixture;
use Ramsey\Uuid\Uuid;

/**
 * Preflight этапа COSTS: нераспознанные затраты и затраты без решения по ОПиУ.
 *
 * Регресс: by-day пишет неизвестную услугу Ozon в `ozon_unknown_<type_id>`, а
 * проверка искала только легаси-корзину `ozon_other_service` и была зелёной;
 * затраты без маппинга давали предупреждение и молча выпадали из ОПиУ.
 */
final class PreflightCostRecognitionTest extends IntegrationTestCase
{
    private const COMPANY_ID = '33333333-3333-3333-3333-000000000011';
    private const OWNER_ID = '44444444-4444-4444-4444-000000000011';

    private Company $company;
    private MonthClosePreflightAction $action;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = UserBuilder::aUser()
            ->withId(self::OWNER_ID)
            ->withEmail('preflight-recognition@example.test')
            ->build();

        $this->company = CompanyBuilder::aCompany()
            ->withId(self::COMPANY_ID)
            ->withOwner($owner)
            ->build();

        $this->em->persist($owner);
        $this->em->persist($this->company);
        CostProjectFixture::persist($this->em, $this->company, MarketplaceType::OZON);
        CostProjectFixture::persist($this->em, $this->company, MarketplaceType::WILDBERRIES);
        $this->em->flush();

        $this->action = self::getContainer()->get(MonthClosePreflightAction::class);
    }

    public function testOzonUnknownServiceBlocksFinalCloseEvenWhenMapped(): void
    {
        $category = $this->category(MarketplaceType::OZON, 'ozon_unknown_900', 'Неразобранная услуга Ozon: NewService');
        $this->mapping($category, plCategoryId: Uuid::uuid4()->toString());
        $this->cost($category, MarketplaceType::OZON);
        $this->cost($category, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON);

        $check = $this->check($result, 'costs_unknown_service_names');
        self::assertTrue($check->blocking);
        self::assertSame(2, $check->value);
        self::assertSame('Неразобранная услуга Ozon: NewService', $check->details[0]['service_name']);
        self::assertSame(2, $check->details[0]['count']);
        self::assertFalse($result->canClose());
    }

    /**
     * Типов нет в справочнике Ozon — названия одинаковые; детали различают
     * услуги по коду категории, а не сливают их в одну строку.
     */
    public function testOzonUnknownServicesWithSameNameAreListedSeparately(): void
    {
        $first = $this->category(MarketplaceType::OZON, 'ozon_unknown_901', 'Неразобранная услуга Ozon');
        $second = $this->category(MarketplaceType::OZON, 'ozon_unknown_902', 'Неразобранная услуга Ozon');
        $this->cost($first, MarketplaceType::OZON);
        $this->cost($first, MarketplaceType::OZON);
        $this->cost($second, MarketplaceType::OZON);
        $this->em->flush();

        $check = $this->check($this->preflight(MarketplaceType::OZON), 'costs_unknown_service_names');

        self::assertCount(2, $check->details);
        self::assertSame('ozon_unknown_901', $check->details[0]['category_code']);
        self::assertSame(2, $check->details[0]['count']);
        self::assertSame('ozon_unknown_902', $check->details[1]['category_code']);
        self::assertSame(1, $check->details[1]['count']);
    }

    public function testLegacyBucketCostWithoutDescriptionIsListedUnderCategoryName(): void
    {
        $bucket = $this->category(MarketplaceType::OZON, 'ozon_other_service', 'Прочие услуги Ozon');
        $this->cost($bucket, MarketplaceType::OZON);
        $this->cost($bucket, MarketplaceType::OZON, description: '');
        $this->cost($bucket, MarketplaceType::OZON, description: '   ');
        $this->em->flush();

        $check = $this->check($this->preflight(MarketplaceType::OZON), 'costs_unknown_service_names');

        self::assertTrue($check->blocking);
        self::assertSame(3, $check->value);
        self::assertCount(1, $check->details);
        self::assertSame('Прочие услуги Ozon', $check->details[0]['service_name']);
        self::assertSame('ozon_other_service', $check->details[0]['category_code']);
        self::assertSame(3, $check->details[0]['count']);
    }

    /**
     * Контрольная сумма перед оперативным закрытием — на тех же строках, что
     * возьмёт закрытие: без нераспознанных затрат Ozon. Перед финальным — все.
     */
    public function testControlSumMatchesWhatPreliminaryCloseTakes(): void
    {
        $plCategoryId = Uuid::uuid4()->toString();
        $logistics = $this->category(MarketplaceType::OZON, 'ozon_logistic_direct', 'Логистика к покупателю Ozon');
        $this->mapping($logistics, plCategoryId: $plCategoryId);
        $this->cost($logistics, MarketplaceType::OZON);
        $unknown = $this->category(MarketplaceType::OZON, 'ozon_unknown_900', 'Неразобранная услуга Ozon: NewService');
        $this->mapping($unknown, plCategoryId: $plCategoryId);
        $this->cost($unknown, MarketplaceType::OZON);
        $this->cost($unknown, MarketplaceType::OZON, operationType: MarketplaceCostOperationType::STORNO);
        $bucket = $this->category(MarketplaceType::OZON, 'ozon_other_service', 'Прочие услуги Ozon');
        $this->mapping($bucket, plCategoryId: $plCategoryId);
        $this->cost($bucket, MarketplaceType::OZON);
        // Не входят в сумму ни в каком режиме, но считаются в счётчиках за весь период.
        $this->cost($this->category(MarketplaceType::OZON, 'ozon_storage', 'Хранение Ozon'), MarketplaceType::OZON);
        $excluded = $this->category(MarketplaceType::OZON, 'ozon_acquiring', 'Эквайринг Ozon');
        $this->mapping($excluded, plCategoryId: null, includeInPl: false);
        $this->cost($excluded, MarketplaceType::OZON);
        $this->em->flush();

        $preliminary = $this->preflight(MarketplaceType::OZON, preliminary: true);
        $final = $this->preflight(MarketplaceType::OZON);

        /** @var UnprocessedCostsQuery $unprocessed */
        $unprocessed = self::getContainer()->get(UnprocessedCostsQuery::class);
        $closeTakes = $unprocessed->getControlSum(self::COMPANY_ID, MarketplaceType::OZON->value, '2026-03-01', '2026-03-31', true);

        self::assertEqualsWithDelta(100.0, (float) $this->check($preliminary, 'costs_control_sum')->value, 0.001);
        self::assertEqualsWithDelta((float) $closeTakes, (float) $this->check($preliminary, 'costs_control_sum')->value, 0.001);
        // 100 логистика + 100 неизвестная − 100 её сторно + 100 легаси-корзина.
        self::assertEqualsWithDelta(200.0, (float) $this->check($final, 'costs_control_sum')->value, 0.001);

        // Остальные счётчики перед оперативным закрытием — по всем затратам периода.
        self::assertSame(6, $this->check($preliminary, 'costs_count')->value);
        self::assertSame(1, $this->check($preliminary, 'costs_without_mapping')->value);
        self::assertSame(1, $this->check($preliminary, 'costs_excluded')->value);
    }

    /**
     * Уже обработанная строка в ОПиУ повторно не уйдёт — и в контрольную сумму
     * не входит; сама аномалия видна и блокирует в «Уже обработанные затраты».
     */
    public function testControlSumExcludesAlreadyProcessedCosts(): void
    {
        $plCategoryId = Uuid::uuid4()->toString();
        $logistics = $this->category(MarketplaceType::OZON, 'ozon_logistic_direct', 'Логистика к покупателю Ozon');
        $this->mapping($logistics, plCategoryId: $plCategoryId);
        $this->cost($logistics, MarketplaceType::OZON);
        $this->cost($logistics, MarketplaceType::OZON);
        $this->em->flush();

        $this->em->getConnection()->executeStatement(
            'UPDATE marketplace_costs SET document_id = :doc WHERE id = (SELECT id FROM marketplace_costs WHERE company_id = :c ORDER BY id LIMIT 1)',
            ['doc' => $this->createDocumentId(), 'c' => self::COMPANY_ID],
        );

        $result = $this->preflight(MarketplaceType::OZON);

        /** @var UnprocessedCostsQuery $unprocessed */
        $unprocessed = self::getContainer()->get(UnprocessedCostsQuery::class);
        $closeTakes = $unprocessed->getControlSum(self::COMPANY_ID, MarketplaceType::OZON->value, '2026-03-01', '2026-03-31');

        self::assertEqualsWithDelta(100.0, (float) $this->check($result, 'costs_control_sum')->value, 0.001);
        self::assertEqualsWithDelta((float) $closeTakes, (float) $this->check($result, 'costs_control_sum')->value, 0.001);
        self::assertTrue($this->check($result, 'costs_already_processed')->blocking);
        self::assertSame(2, $this->check($result, 'costs_count')->value);
    }

    public function testControlSumBeforePreliminaryCloseExcludesLegacyBucketForWildberries(): void
    {
        $plCategoryId = Uuid::uuid4()->toString();
        $storage = $this->category(MarketplaceType::WILDBERRIES, 'storage', 'Хранение WB');
        $this->mapping($storage, plCategoryId: $plCategoryId);
        $this->cost($storage, MarketplaceType::WILDBERRIES);
        $bucket = $this->category(MarketplaceType::WILDBERRIES, 'ozon_other_service', 'Прочие услуги');
        $this->mapping($bucket, plCategoryId: $plCategoryId);
        $this->cost($bucket, MarketplaceType::WILDBERRIES);
        $this->em->flush();

        $preliminary = $this->preflight(MarketplaceType::WILDBERRIES, preliminary: true);
        $final = $this->preflight(MarketplaceType::WILDBERRIES);

        self::assertEqualsWithDelta(100.0, (float) $this->check($preliminary, 'costs_control_sum')->value, 0.001);
        self::assertEqualsWithDelta(200.0, (float) $this->check($final, 'costs_control_sum')->value, 0.001);
    }

    public function testOzonUnknownServiceOnlyWarnsBeforePreliminaryClose(): void
    {
        $category = $this->category(MarketplaceType::OZON, 'ozon_unknown_900', 'Неразобранная услуга Ozon: NewService');
        $this->cost($category, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON, preliminary: true);

        $unknown = $this->check($result, 'costs_unknown_service_names');
        self::assertFalse($unknown->passed);
        self::assertFalse($unknown->blocking);

        // Незамапленная нераспознанная затрата показана один раз — в проверке 3.
        $withoutMapping = $this->check($result, 'costs_without_mapping');
        self::assertTrue($withoutMapping->passed);
        self::assertStringContainsString('Нераспознанные операции', $withoutMapping->message);

        self::assertTrue($result->canClose());
    }

    /**
     * Незамапленная нераспознанная затрата блокирует через проверку 3 и не
     * дублируется в «Маппинг затрат к ОПиУ»; распознанные без маппинга — там.
     */
    public function testUnmappedUnrecognizedCostIsNotReportedTwice(): void
    {
        $unknown = $this->category(MarketplaceType::OZON, 'ozon_unknown_900', 'Неразобранная услуга Ozon: NewService');
        $this->cost($unknown, MarketplaceType::OZON);
        $this->cost($unknown, MarketplaceType::OZON);
        $storage = $this->category(MarketplaceType::OZON, 'ozon_storage', 'Хранение Ozon');
        $this->cost($storage, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON);

        $unrecognized = $this->check($result, 'costs_unknown_service_names');
        self::assertTrue($unrecognized->blocking);
        self::assertSame(2, $unrecognized->value);

        $withoutMapping = $this->check($result, 'costs_without_mapping');
        self::assertTrue($withoutMapping->blocking);
        self::assertSame(1, $withoutMapping->value);
        self::assertSame(['ozon_storage'], array_column($withoutMapping->details, 'category_code'));

        self::assertFalse($result->canClose());
    }

    public function testMappedOzonCatalogCostPassesBothChecks(): void
    {
        $category = $this->category(MarketplaceType::OZON, 'ozon_logistic_direct', 'Логистика к покупателю Ozon');
        $this->mapping($category, plCategoryId: Uuid::uuid4()->toString());
        $this->cost($category, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON);

        self::assertTrue($this->check($result, 'costs_unknown_service_names')->passed);
        self::assertTrue($this->check($result, 'costs_without_mapping')->passed);
        self::assertTrue($result->canClose());
    }

    public function testCostWithoutMappingBlocksFinalClose(): void
    {
        $category = $this->category(MarketplaceType::OZON, 'ozon_storage', 'Хранение Ozon');
        $this->cost($category, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON);

        $check = $this->check($result, 'costs_without_mapping');
        self::assertTrue($check->blocking);
        self::assertSame(1, $check->value);
        self::assertSame('ozon_storage', $check->details[0]['category_code']);
        self::assertFalse($result->canClose());
    }

    public function testMappingIncludedInPlWithoutArticleBlocksFinalClose(): void
    {
        $category = $this->category(MarketplaceType::OZON, 'ozon_storage', 'Хранение Ozon');
        $this->mapping($category, plCategoryId: null);
        $this->cost($category, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON);

        self::assertTrue($this->check($result, 'costs_without_mapping')->blocking);
        self::assertFalse($result->canClose());
    }

    public function testExplicitExclusionFromPlIsADecision(): void
    {
        $category = $this->category(MarketplaceType::OZON, 'ozon_storage', 'Хранение Ozon');
        $this->mapping($category, plCategoryId: null, includeInPl: false);
        $this->cost($category, MarketplaceType::OZON);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::OZON);

        self::assertTrue($this->check($result, 'costs_without_mapping')->passed);
        self::assertFalse($this->check($result, 'costs_excluded')->blocking);
        self::assertTrue($result->canClose());
    }

    public function testWbUnknownDeductionWithoutMappingBlocksFinalClose(): void
    {
        $category = $this->category(MarketplaceType::WILDBERRIES, 'wb_novoe_uderzhanie', 'Новое удержание');
        $this->cost($category, MarketplaceType::WILDBERRIES);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::WILDBERRIES);

        $check = $this->check($result, 'costs_unknown_service_names');
        self::assertTrue($check->blocking);
        self::assertSame('Новое удержание', $check->details[0]['service_name']);
        self::assertFalse($check->details[0]['decided']);
        self::assertTrue($this->check($result, 'costs_without_mapping')->passed);
        self::assertFalse($result->canClose());
    }

    public function testWbWithoutMappingListsOnlyCatalogCategories(): void
    {
        $unknown = $this->category(MarketplaceType::WILDBERRIES, 'wb_novoe_uderzhanie', 'Новое удержание');
        $this->cost($unknown, MarketplaceType::WILDBERRIES);
        $storage = $this->category(MarketplaceType::WILDBERRIES, 'storage', 'Хранение WB');
        $this->cost($storage, MarketplaceType::WILDBERRIES);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::WILDBERRIES);

        self::assertSame(1, $this->check($result, 'costs_unknown_service_names')->value);
        $withoutMapping = $this->check($result, 'costs_without_mapping');
        self::assertTrue($withoutMapping->blocking);
        self::assertSame(1, $withoutMapping->value);
        self::assertSame(['storage'], array_column($withoutMapping->details, 'category_code'));
    }

    public function testMappedWbUnknownDeductionOnlyWarns(): void
    {
        $category = $this->category(MarketplaceType::WILDBERRIES, 'wb_novoe_uderzhanie', 'Новое удержание');
        $this->mapping($category, plCategoryId: Uuid::uuid4()->toString());
        $this->cost($category, MarketplaceType::WILDBERRIES);
        $this->seedReadyWbDays('2026-03-01', '2026-03-31');
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::WILDBERRIES);

        $check = $this->check($result, 'costs_unknown_service_names');
        self::assertFalse($check->passed);
        self::assertFalse($check->blocking);
        self::assertTrue($check->details[0]['decided']);
        self::assertTrue($result->canClose());
    }

    public function testMarketplaceWithoutCatalogSkipsRecognitionCheck(): void
    {
        $category = $this->category(MarketplaceType::YANDEX_MARKET, 'ym_anything', 'Услуга Маркета');
        $this->mapping($category, plCategoryId: Uuid::uuid4()->toString());
        $this->cost($category, MarketplaceType::YANDEX_MARKET);
        $this->em->flush();

        $result = $this->preflight(MarketplaceType::YANDEX_MARKET);

        self::assertTrue($this->check($result, 'costs_unknown_service_names')->passed);
    }

    /**
     * Тест про распознавание затрат, а не про покрытие дней: период приводим в состояние «все дни готовы»,
     * чтобы проверка готовности отчётов (R-04) не заслоняла предмет теста.
     */
    private function seedReadyWbDays(string $from, string $to): void
    {
        for ($day = new \DateTimeImmutable($from); $day <= new \DateTimeImmutable($to); $day = $day->modify('+1 day')) {
            $this->em->persist(MarketplaceFinancialReportSyncStatusBuilder::aStatus()
                ->withCompanyId(self::COMPANY_ID)
                ->withBusinessDate($day->format('Y-m-d'))
                ->build());
        }
    }

    private function preflight(MarketplaceType $marketplace, bool $preliminary = false): PreflightResult
    {
        return ($this->action)(new PreflightMonthCloseCommand(
            companyId: self::COMPANY_ID,
            marketplace: $marketplace->value,
            year: 2026,
            month: 3,
            stage: CloseStage::COSTS,
            preliminary: $preliminary,
        ));
    }

    private function check(PreflightResult $result, string $key): PreflightCheck
    {
        foreach ($result->checks as $check) {
            if ($check->key === $key) {
                return $check;
            }
        }

        self::fail(sprintf('Проверка %s отсутствует', $key));
    }

    private function createDocumentId(): string
    {
        $document = new Document(Uuid::uuid4()->toString(), $this->company);
        $this->em->persist($document);
        $this->em->flush();

        return (string) $document->getId();
    }

    private function category(MarketplaceType $marketplace, string $code, string $name): MarketplaceCostCategory
    {
        $category = new MarketplaceCostCategory(Uuid::uuid4()->toString(), $this->company, $marketplace);
        $category->setCode($code);
        $category->setName($name);
        $this->em->persist($category);

        return $category;
    }

    private function mapping(MarketplaceCostCategory $category, ?string $plCategoryId, bool $includeInPl = true): void
    {
        $this->em->persist(new MarketplaceCostPLMapping(
            Uuid::uuid4()->toString(),
            self::COMPANY_ID,
            $category,
            $plCategoryId,
            $includeInPl,
        ));
    }

    private function cost(
        MarketplaceCostCategory $category,
        MarketplaceType $marketplace,
        ?string $description = null,
        MarketplaceCostOperationType $operationType = MarketplaceCostOperationType::CHARGE,
    ): void {
        $cost = new MarketplaceCost(Uuid::uuid4()->toString(), $this->company, $marketplace, $category);
        $cost->setAmount('100.00');
        $cost->setCostDate(new \DateTimeImmutable('2026-03-10'));
        $cost->setOperationType($operationType);
        $cost->setExternalId('ext-'.Uuid::uuid4()->toString());
        if (null !== $description) {
            $cost->setDescription($description);
        }
        $this->em->persist($cost);
    }
}
