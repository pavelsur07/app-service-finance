<?php

declare(strict_types=1);

namespace App\Tests\Unit\Marketplace\Ozon\Domain;

use App\Marketplace\Ozon\Domain\OzonCostCategory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Контрактный тест OzonCostCategory.
 *
 * Гарантирует целостность справочника:
 * - нет дублей кодов, service_name, operation_type
 * - все поля заполнены
 * - widgetGroup / xlsxGroup из фиксированного набора
 *
 * Если кто-то добавит дубль или опечатку в группе — тест упадёт.
 *
 * Запуск: php bin/phpunit tests/Unit/Marketplace/Ozon/Domain/OzonCostCategoryTest.php
 */
final class OzonCostCategoryTest extends TestCase
{
    /**
     * @var array<string, string>
     */
    private const NEW_OZON_TYPES = [
        'InsuranceServiceSellerItem' => 'ozon_stock_insurance',
        'OperationLabelBrandVerified' => 'ozon_brand_verified',
        'OperationMarketplaceSendingPushNotifications' => 'ozon_sending_push_notifications',
        'OperationLabelOriginal' => 'ozon_original_label',
        'OperationMarketplaceServicePartialCompensationToClient' => 'ozon_partial_compensation_to_client',
        'MarketplaceServiceItemTemporaryStorage' => 'ozon_temporary_storage',
        'OperationMarketplaceSubscriptionMarketingServicesCost' => 'ozon_marketing_services_subscription',
        'DefectFineShipmentDelayRatedCancelled' => 'ozon_fines_shipment_delay_rated_cancelled',
        'Charity' => 'ozon_charity',
        'OperationMarketplaceInternetSiteAdvertising' => 'ozon_site_advertising',
        'MarketplaceMarketingActionCostOperation' => 'ozon_marketing_action_operation',
        'OperationMarketplaceItemPinReview' => 'ozon_pin_review',
        'DefectFineIncomplete' => 'ozon_fines_incomplete',
        'DefectFineWrongItem' => 'ozon_fines_wrong_item',
        'DefectRateShipmentDelay' => 'ozon_defect_rate_shipment_delay',
        'DefectRateIncomplete' => 'ozon_defect_rate_incomplete',
        'DefectRateWrongItem' => 'ozon_defect_rate_wrong_item',
        'DefectRateCancellation' => 'ozon_defect_rate_cancellation',
        'OperationMarketplaceItemAdditionalPackagingAtWarehouse' => 'ozon_additional_packaging_warehouse',
        'DefectFineShipmentDelayRated' => 'ozon_fines_shipment_delay_rated',
        'MarketplaceServiceItemServiceFeeRFBS' => 'ozon_service_fee_rfbs',
        'DefectFineCancellation' => 'ozon_fines_cancellation',
        'DefectFineShipmentDelay' => 'ozon_fines_shipment_delay',
    ];

    /**
     * Услуги справочника Ozon, которые намеренно НЕ размечены и при первом
     * приходе денег должны попасть в «неразобранные» (`ozon_unknown_<id>`).
     *
     * У каждой либо нет категории с тем же смыслом в каталоге, либо такая
     * категория ни разу не получала денег, и совпадение по названию нечем
     * подтвердить. Неверная разметка тише, чем неразобранная затрата: первая
     * уходит в чужую строку ОПиУ без следа, вторая видна в очереди на разбор.
     *
     * Разметить услугу — перенести её отсюда в `accrualTypeNames` категории.
     * Новая услуга в справочнике Ozon — решить, куда она идёт, иначе упадёт
     * testEveryDictionaryServiceIsMappedOrAwaitingClassification.
     */
    private const AWAITING_CLASSIFICATION = [
        // Продвижение и маркетинг без своей категории
        'BrandPromotion', 'BrandShelf', 'ExternalPromotion', 'SocialMediaAdvertising',
        'LeadGeneration', 'OrdersBooking', 'FirstCustomerReview',
        'PremiumMembership',
        // Контент и сервисы кабинета
        'ItemCloning', 'Moderation', 'OzonData', 'Stencil', 'VideoCover', 'IncreaseAssortmentLimit',
        // Возвраты и отмены: несколько кандидатов в каталоге, денег у них не было
        'Cancellation', 'ClientReturn', 'PartialReturn', 'PreparingToReturn', 'ReturnStorageInTheWarehouse',
        // Логистика и обработка отправлений: несколько кандидатов или нет денег
        'Shipment', 'Pick-Up', 'PickUpCourierArrangement', 'PickUpCourierDelivery',
        'CrossDockPickUpCourierDelivery', 'CourierPickUpByOzon', 'CourierPickUpReinvoice', 'LastMilePickUpPoint',
        'ClickAndCollect', 'QuantProcessingDrop', 'PackageUnitProcessing', 'OversizedExtraHandling',
        'ItemSealing', 'PackmanCisPacking', 'Marking',
        // Штрафы и индекс ошибок без однозначной категории
        'DefectRate', 'DefectFineModeration', 'DefectFineCounterfeitGoods',
        // Взаиморасчёты, претензии, обеспечительные платежи — не услуги
        'SaleCommission', 'ClaimCommission', 'CorrectionCommission', 'SetOff', 'VolumeObligationReward',
        'BrandDeposit', 'KazakhstanBuyerInstallment',
        // rFBS и международная логистика
        'RfbsDomesticAgentFee', 'RfbsDomesticDelivery', 'RfbsEasyReturn',
        'RfbsGlobalAgentFee', 'RfbsGlobalDelivery', 'RfbsGlobalIntermediaryService',
        'RfbsGlobalPlatformConnectionService', 'RfbsBuyerDelivery', 'InternationalLogisticDelta',
        'OzonGlobalLogisticsDelivery',
        // B2C-отправления
        'B2CTemporaryPlacement', 'B2CDisposal', 'B2CInsuranceCompensation', 'B2CInsuranceShipping',
        'B2C Drop-Off', 'B2C Drop-Off Agent', 'B2CContainerPacking', 'B2CContainerPackage',
        'B2CCourierClientReinvoice', 'B2CDeliveryToHandoverPlaceByOzon', 'B2CPickUpPointClientReinvoice',
        'B2CPickUpPointReturnAcceptance', 'B2CLogistics', 'B2CBackwardLogistics',
    ];

    /**
     * Каждый код уникален.
     */
    public function testNoDuplicateCodes(): void
    {
        $codes = [];
        foreach (OzonCostCategory::all() as $c) {
            $this->assertArrayNotHasKey(
                $c->code,
                $codes,
                sprintf('Дублирующийся code: "%s"', $c->code),
            );
            $codes[$c->code] = true;
        }
    }

    /**
     * Каждый service_name встречается ровно один раз во всём справочнике.
     */
    public function testNoDuplicateServiceNames(): void
    {
        $seen = [];
        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->serviceNames as $name) {
                $this->assertArrayNotHasKey(
                    $name,
                    $seen,
                    sprintf(
                        'service_name "%s" дублируется: в "%s" и "%s"',
                        $name,
                        $seen[$name] ?? '?',
                        $c->code,
                    ),
                );
                $seen[$name] = $c->code;
            }
        }
    }

    /**
     * Каждое имя справочника by-day встречается ровно один раз.
     *
     * Опечатка или дубль здесь молча отправят затрату в чужую категорию, а
     * оттуда — в чужую строку ОПиУ.
     */
    public function testNoDuplicateAccrualTypeNames(): void
    {
        $seen = [];
        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->accrualTypeNames as $name) {
                $this->assertArrayNotHasKey(
                    $name,
                    $seen,
                    sprintf(
                        'accrual type name "%s" дублируется: в "%s" и "%s"',
                        $name,
                        $seen[$name] ?? '?',
                        $c->code,
                    ),
                );
                $seen[$name] = $c->code;
            }
        }
    }

    /**
     * Каждое имя справочника by-day находится обратным поиском и приводит
     * ровно к той категории, в которой объявлено.
     */
    public function testEveryAccrualTypeNameResolvesBackToItsCategory(): void
    {
        $checked = 0;
        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->accrualTypeNames as $name) {
                self::assertSame($c->code, OzonCostCategory::findByAccrualTypeName($name)?->code, $name);
                ++$checked;
            }
        }

        self::assertGreaterThan(0, $checked, 'Справочник by-day не размечен ни одной услугой.');
    }

    /**
     * Ни одно размеченное имя не выдумано: каждое есть в справочнике Ozon
     * /v1/finance/accrual/types, снятом с боевого кабинета.
     *
     * Опечатка в имени не ломает ничего видимого — услуга просто не находится
     * и молча уходит в «неразобранные», минуя ОПиУ. Один такой случай уже был:
     * DefectFineShipmentDelay вместо DefectFineShipmentDelayRate.
     */
    public function testEveryAccrualTypeNameExistsInOzonDictionary(): void
    {
        $dictionary = self::ozonAccrualDictionary();

        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->accrualTypeNames as $name) {
                self::assertArrayHasKey(
                    $name,
                    $dictionary,
                    sprintf('accrual type name "%s" (категория "%s") отсутствует в справочнике Ozon', $name, $c->code),
                );
            }
        }
    }

    /**
     * Услуги, размеченные по дословному совпадению описания Ozon с именем
     * нашей категории, остаются закреплёнными именно за ней.
     *
     * Разметка этих шести сделана механически: description из справочника
     * совпадает с name категории с точностью до нашего суффикса « Ozon».
     * Тест перепроверяет это по самому справочнику, а не по копии решения,
     * поэтому переименование категории или переезд услуги в другую сразу
     * станут видны.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function exactDictionaryMatches(): iterable
    {
        yield 'BackwardShipment' => ['BackwardShipment', 'ozon_logistic_return_trans'];
        yield 'FlexiblePayments' => ['FlexiblePayments', 'ozon_flexible_payment'];
        yield 'Fulfillment' => ['Fulfillment', 'ozon_fulfillment'];
        yield 'RealizationReportCorrection' => ['RealizationReportCorrection', 'ozon_service_correction'];
        yield 'ReviewsPin' => ['ReviewsPin', 'ozon_pin_review'];
        yield 'VolumeWeightCharacteristicsProcessing' => ['VolumeWeightCharacteristicsProcessing', 'ozon_ovh_processing'];
        yield 'DefectFineComplaint' => ['DefectFineComplaint', 'ozon_fines_customer_complaint'];
        yield 'Drop-Off' => ['Drop-Off', 'ozon_dropoff'];
        yield 'Marketing' => ['Marketing', 'ozon_marketing_services'];
        yield 'SellerReturnPreparationByPartner' => ['SellerReturnPreparationByPartner', 'ozon_return_preparation_partner'];
        yield 'SellerReturnDelivery' => ['SellerReturnDelivery', 'ozon_return_export_delivery'];
        yield 'DefectFineErrors' => ['DefectFineErrors', 'ozon_defect_rate_fine'];
        yield 'CrossDockDeliveryToAcceptancePoint' => ['CrossDockDeliveryToAcceptancePoint', 'ozon_cargo_delivery_acceptance_point'];
        yield 'CrossDockPartnerHandling' => ['CrossDockPartnerHandling', 'ozon_cargo_handling_partner'];
        yield 'CourierDeliveryReinvoice' => ['CourierDeliveryReinvoice', 'ozon_courier_delivery_partner'];
        yield 'CourierDeliveryReinvoiceReturn' => ['CourierDeliveryReinvoiceReturn', 'ozon_courier_return_partner'];
        yield 'CargoCourierDeliveryReinvoice' => ['CargoCourierDeliveryReinvoice', 'ozon_cargo_courier_delivery_partner'];
    }

    #[DataProvider('exactDictionaryMatches')]
    public function testExactDictionaryMatchKeepsItsCategory(string $typeName, string $expectedCode): void
    {
        $dictionary = self::ozonAccrualDictionary();

        self::assertArrayHasKey($typeName, $dictionary, sprintf('услуги "%s" нет в справочнике Ozon', $typeName));

        $category = OzonCostCategory::findByAccrualTypeName($typeName);

        self::assertNotNull($category, sprintf('услуга "%s" не размечена', $typeName));
        self::assertSame($expectedCode, $category->code);

        $withoutSuffix = preg_replace('/ Ozon$/u', '', $category->name) ?? $category->name;

        self::assertSame(
            $dictionary[$typeName],
            $withoutSuffix,
            sprintf(
                'разметка "%s" перестала быть дословной: Ozon называет услугу «%s», категория — «%s»',
                $typeName,
                $dictionary[$typeName],
                $category->name,
            ),
        );
    }

    /**
     * По каждой услуге справочника решение принято явно: она либо размечена,
     * либо стоит в AWAITING_CLASSIFICATION. Иначе услуга становится видна
     * только после того, как деньги по ней уже прошли мимо ОПиУ.
     */
    public function testEveryDictionaryServiceIsMappedOrAwaitingClassification(): void
    {
        $undecided = [];
        foreach (array_keys(self::ozonAccrualDictionary()) as $name) {
            if (null === OzonCostCategory::findByAccrualTypeName($name) && !\in_array($name, self::AWAITING_CLASSIFICATION, true)) {
                $undecided[] = $name;
            }
        }

        self::assertSame([], $undecided, 'Услуги справочника Ozon без решения: разметить или добавить в AWAITING_CLASSIFICATION.');
    }

    public function testAwaitingServiceIsNotMappedAndExistsInDictionary(): void
    {
        $dictionary = self::ozonAccrualDictionary();

        self::assertSame(self::AWAITING_CLASSIFICATION, array_values(array_unique(self::AWAITING_CLASSIFICATION)));

        foreach (self::AWAITING_CLASSIFICATION as $name) {
            self::assertArrayHasKey($name, $dictionary, sprintf('услуги "%s" нет в справочнике Ozon', $name));
            self::assertNull(
                OzonCostCategory::findByAccrualTypeName($name),
                sprintf('услуга "%s" размечена — убрать её из AWAITING_CLASSIFICATION', $name),
            );
        }
    }

    /**
     * Справочник услуг Ozon, снятый с боевого кабинета: имя услуги → описание.
     *
     * @return array<string, string>
     */
    private static function ozonAccrualDictionary(): array
    {
        $path = __DIR__.'/../../../../Fixtures/Marketplace/Ozon/accrual_types.json';
        $raw = file_get_contents($path);

        self::assertIsString($raw, 'не прочитан справочник услуг Ozon: '.$path);

        $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);

        self::assertIsArray($decoded);
        self::assertArrayHasKey('accrual_types', $decoded);
        self::assertIsArray($decoded['accrual_types']);

        $dictionary = [];
        foreach ($decoded['accrual_types'] as $type) {
            self::assertIsArray($type);
            self::assertIsString($type['name'] ?? null);
            self::assertIsString($type['description'] ?? null);

            $dictionary[$type['name']] = $type['description'];
        }

        self::assertNotSame([], $dictionary, 'справочник услуг Ozon пуст');

        return $dictionary;
    }

    /**
     * Каждый operation_type встречается ровно один раз во всём справочнике.
     */
    public function testNoDuplicateOperationTypes(): void
    {
        $seen = [];
        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->operationTypes as $opType) {
                $this->assertArrayNotHasKey(
                    $opType,
                    $seen,
                    sprintf(
                        'operation_type "%s" дублируется: в "%s" и "%s"',
                        $opType,
                        $seen[$opType] ?? '?',
                        $c->code,
                    ),
                );
                $seen[$opType] = $c->code;
            }
        }
    }

    /**
     * Ни один ключ не встречается одновременно в serviceNames и operationTypes
     * разных (или одной) категории.
     */
    public function testNoOverlapBetweenServiceNamesAndOperationTypes(): void
    {
        $serviceNames = [];
        $operationTypes = [];

        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->serviceNames as $name) {
                $serviceNames[$name] = $c->code;
            }
            foreach ($c->operationTypes as $opType) {
                $operationTypes[$opType] = $c->code;
            }
        }

        $overlap = array_intersect_key($serviceNames, $operationTypes);
        $this->assertEmpty(
            $overlap,
            sprintf('Ключи пересекаются между serviceNames и operationTypes: %s', implode(', ', array_keys($overlap))),
        );
    }

    /**
     * Каждый код имеет непустое имя.
     */
    public function testEveryCodeHasNonEmptyName(): void
    {
        foreach (OzonCostCategory::all() as $c) {
            $this->assertNotEmpty(
                $c->name,
                sprintf('Код "%s" имеет пустое имя', $c->code),
            );
        }
    }

    /**
     * Каждый код имеет непустой code.
     */
    public function testEveryCodeHasNonEmptyCode(): void
    {
        foreach (OzonCostCategory::all() as $c) {
            $this->assertNotEmpty($c->code, 'Найден элемент с пустым code');
        }
    }

    /**
     * widgetGroup принадлежит фиксированному набору (5 групп).
     */
    public function testWidgetGroupBelongsToKnownSet(): void
    {
        $allowedGroups = [
            'Вознаграждение',
            'Услуги доставки и FBO',
            'Услуги партнёров',
            'Продвижение и реклама',
            'Другие услуги и штрафы',
        ];

        foreach (OzonCostCategory::all() as $c) {
            $this->assertContains(
                $c->widgetGroup,
                $allowedGroups,
                sprintf('Код "%s" имеет неизвестный widgetGroup: "%s"', $c->code, $c->widgetGroup),
            );
        }
    }

    /**
     * xlsxGroup принадлежит фиксированному набору (7 групп).
     */
    public function testXlsxGroupBelongsToKnownSet(): void
    {
        $allowedGroups = [
            'Вознаграждение Ozon',
            'Продвижение и реклама',
            'Услуги доставки',
            'Услуги FBO',
            'Услуги партнёров',
            'Другие услуги и штрафы',
            'Компенсации и декомпенсации',
        ];

        foreach (OzonCostCategory::all() as $c) {
            $this->assertContains(
                $c->xlsxGroup,
                $allowedGroups,
                sprintf('Код "%s" имеет неизвестный xlsxGroup: "%s"', $c->code, $c->xlsxGroup),
            );
        }
    }

    /**
     * findByCode возвращает корректную категорию.
     */
    public function testFindByCodeReturnsCorrectCategory(): void
    {
        foreach (OzonCostCategory::all() as $c) {
            $found = OzonCostCategory::findByCode($c->code);
            $this->assertNotNull($found, sprintf('findByCode("%s") вернул null', $c->code));
            $this->assertSame($c->code, $found->code);
            $this->assertSame($c->name, $found->name);
        }
    }

    /**
     * Распознанные коды — каталог без легаси-корзины неизвестных услуг.
     */
    public function testRecognizedCodesAreCatalogWithoutLegacyBucket(): void
    {
        $recognized = OzonCostCategory::recognizedCodes();

        self::assertContains('ozon_logistic_direct', $recognized);
        self::assertNotContains('ozon_other_service', $recognized);
        self::assertNotContains('ozon_unknown_1', $recognized);
        self::assertCount(\count(OzonCostCategory::byCode()) - 1, $recognized);
    }

    /**
     * findByCode возвращает null для неизвестного кода.
     */
    public function testFindByCodeReturnsNullForUnknown(): void
    {
        $this->assertNull(OzonCostCategory::findByCode('nonexistent_code'));
    }

    /**
     * findByServiceName возвращает корректную категорию для каждого service name.
     */
    public function testFindByServiceNameReturnsCorrectCategory(): void
    {
        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->serviceNames as $name) {
                $found = OzonCostCategory::findByServiceName($name);
                $this->assertNotNull($found, sprintf('findByServiceName("%s") вернул null', $name));
                $this->assertSame(
                    $c->code,
                    $found->code,
                    sprintf('findByServiceName("%s") вернул "%s", ожидается "%s"', $name, $found->code, $c->code),
                );
            }
        }
    }

    /**
     * findByOperationType возвращает корректную категорию для каждого operation type.
     */
    public function testFindByOperationTypeReturnsCorrectCategory(): void
    {
        foreach (OzonCostCategory::all() as $c) {
            foreach ($c->operationTypes as $opType) {
                $found = OzonCostCategory::findByOperationType($opType);
                $this->assertNotNull($found, sprintf('findByOperationType("%s") вернул null', $opType));
                $this->assertSame(
                    $c->code,
                    $found->code,
                    sprintf('findByOperationType("%s") вернул "%s", ожидается "%s"', $opType, $found->code, $c->code),
                );
            }
        }
    }

    /**
     * byCode возвращает все категории.
     */
    public function testByCodeContainsAllCategories(): void
    {
        $byCode = OzonCostCategory::byCode();
        $all = OzonCostCategory::all();

        $this->assertCount(count($all), $byCode);
    }

    public function testNewOperationTypesAndServiceNameResolveToDedicatedCategories(): void
    {
        $names = [];

        foreach (self::NEW_OZON_TYPES as $input => $expectedCode) {
            $category = OzonCostCategory::findByServiceName($input)
                ?? OzonCostCategory::findByOperationType($input);

            $this->assertNotNull($category, sprintf('"%s" должен быть заведён в OzonCostCategory', $input));
            $this->assertSame($expectedCode, $category->code, sprintf('"%s" должен иметь dedicated category code', $input));
            $this->assertNotSame('ozon_other_service', $category->code, sprintf('"%s" не должен попадать в прочие', $input));
            $this->assertNotSame('Прочие услуги Ozon', $category->name, sprintf('"%s" должен иметь читаемое имя', $input));
            $this->assertStringNotContainsString('Проч', $category->name, sprintf('"%s" не должен иметь имя из группы прочих', $input));
            $this->assertArrayNotHasKey($category->name, $names, sprintf('"%s" должен иметь уникальное имя', $input));

            $names[$category->name] = $input;
        }
    }
}
