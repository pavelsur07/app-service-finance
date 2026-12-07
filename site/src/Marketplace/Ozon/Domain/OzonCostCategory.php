<?php

declare(strict_types=1);

namespace App\Marketplace\Ozon\Domain;

/**
 * Единый справочник категорий затрат Ozon — единственный источник правды.
 *
 * Каждый category_code описан полностью: имя, группа виджета, группа xlsx,
 * список service_name (из services[].name API Ozon) и operation_type
 * (из operation_type / operation_type_name для операций без services[]).
 *
 * Все остальные мапы (OzonServiceCategoryMap, OzonXlsxServiceGroupMap) читают
 * данные отсюда; другим модулям справочник отдаёт CostCategoryCatalogFacade.
 *
 * При добавлении нового кода Ozon — добавить ТОЛЬКО сюда.
 */
final readonly class OzonCostCategory
{
    /**
     * @param string[] $serviceNames Имена сервисов из services[].name в API Ozon
     * @param string[] $operationTypes Коды operation_type / operation_type_name для операций без services[]
     * @param string[] $accrualTypeNames Имена из справочника /v1/finance/accrual/types
     */
    public function __construct(
        public string $code,
        public string $name,
        public string $widgetGroup,
        public string $xlsxGroup,
        public array $serviceNames = [],
        public array $operationTypes = [],
        public array $accrualTypeNames = [],
    ) {
    }

    // -------------------------------------------------------------------------
    // Registry
    // -------------------------------------------------------------------------

    /**
     * @return OzonCostCategory[]
     */
    public static function all(): array
    {
        /** @var OzonCostCategory[]|null $cache */
        static $cache = null;

        if (null !== $cache) {
            return $cache;
        }

        $cache = [
            // =================================================================
            // Вознаграждение
            // =================================================================
            new self(
                code: 'ozon_sale_commission',
                name: 'Комиссия Ozon за продажу',
                widgetGroup: 'Вознаграждение',
                xlsxGroup: 'Вознаграждение Ozon',
            ),
            new self(
                code: 'ozon_brand_commission',
                name: 'Брендовая комиссия Ozon',
                widgetGroup: 'Вознаграждение',
                xlsxGroup: 'Вознаграждение Ozon',
                serviceNames: ['MarketplaceServiceBrandCommission'],
                accrualTypeNames: ['BrandCommission'],
            ),

            // =================================================================
            // Услуги доставки и FBO → Услуги доставки (xlsx)
            // =================================================================
            new self(
                code: 'ozon_logistic_direct',
                name: 'Логистика к покупателю Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDirectFlowLogistic'],
                accrualTypeNames: ['Logistic'],
            ),
            new self(
                code: 'ozon_rfbs_client_delivery_charge',
                name: 'Перечисление за доставку от покупателя',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                accrualTypeNames: ['RfbsClientDeliveryCharge'],
            ),
            new self(
                code: 'ozon_logistic_direct_vdc',
                name: 'Логистика к покупателю (вРЦ) Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDirectFlowLogisticVDC'],
            ),
            new self(
                code: 'ozon_logistic_direct_trans',
                name: 'Магистраль к покупателю Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDirectFlowTrans'],
            ),
            new self(
                code: 'ozon_logistic_delivery',
                name: 'Доставка до покупателя Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceDeliveryCostItem'],
            ),
            new self(
                code: 'ozon_logistic_kgt',
                name: 'Доставка КГТ Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDeliveryKGT'],
            ),
            new self(
                code: 'ozon_logistic_return',
                name: 'Обратная логистика Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemReturnFlowLogistic'],
                accrualTypeNames: ['ReturnFlowLogistic'],
            ),
            new self(
                code: 'ozon_logistic_return_trans',
                name: 'Обратная магистраль Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemReturnFlowTrans'],
                accrualTypeNames: ['BackwardShipment'],
            ),
            new self(
                code: 'ozon_logistic_inbound',
                name: 'Кросс-докинг (поставка) Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['ItemAdvertisementForSupplierLogistic'],
            ),
            new self(
                code: 'ozon_logistic_inbound_seller',
                name: 'ТЭУ (поставка продавцом) Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['ItemAdvertisementForSupplierLogisticSeller'],
            ),
            new self(
                code: 'ozon_dropoff_pvz',
                name: 'Обработка отправления ПВЗ Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDropoffPVZ'],
            ),
            new self(
                code: 'ozon_dropoff_ff',
                name: 'Обработка отправления FF Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDropoffFF'],
            ),
            new self(
                code: 'ozon_dropoff_sc',
                name: 'Обработка отправления СЦ Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDropoffSC'],
            ),
            new self(
                code: 'ozon_dropoff_ppz',
                name: 'Обработка отправления ППЗ Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDropoffPPZ'],
            ),
            new self(
                code: 'ozon_dropoff',
                name: 'Обработка отправления Drop-off Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                accrualTypeNames: ['Drop-Off'],
            ),
            new self(
                code: 'ozon_delivery_to_handover_place',
                name: 'Доставка до места передачи Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemDeliveryToHandoverPlaceOzon'],
                accrualTypeNames: ['DeliveryToHandoverPlaceByOzon'],
            ),
            new self(
                code: 'ozon_delivery',
                name: 'Доставка Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
            ),
            new self(
                code: 'ozon_return_delivery',
                name: 'Обратная доставка Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                operationTypes: [
                    'OperationReturnGoodsFBSofRMS',
                    'OperationSellerReturnsCargoAssortmentInvalid',
                    'OperationSellerReturnsCargoAssortmentValid',
                ],
            ),
            new self(
                code: 'ozon_return_partial',
                name: 'Обработка частичного возврата Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceServiceItemReturnPartGoodsCustomer'],
            ),
            new self(
                code: 'ozon_return_not_delivered',
                name: 'Возврат невостребованного товара Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceNotDeliveredCostItem'],
            ),
            new self(
                code: 'ozon_return_after_delivery',
                name: 'Возврат после доставки Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceReturnAfterDeliveryCostItem'],
            ),
            new self(
                code: 'ozon_return_storage_pvz',
                name: 'Краткосрочное хранение возврата ПВЗ Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceReturnStorageServiceAtThePickupPointFbsItem'],
            ),
            new self(
                code: 'ozon_return_storage_wh',
                name: 'Долгосрочное хранение возврата склад Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги доставки',
                serviceNames: ['MarketplaceReturnStorageServiceInTheWarehouseFbsItem'],
            ),

            // =================================================================
            // Услуги доставки и FBO → Услуги FBO (xlsx)
            // =================================================================
            new self(
                code: 'ozon_crossdocking',
                name: 'Кросс-докинг Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['MarketplaceServiceItemCrossdocking'],
                accrualTypeNames: ['CrossDock'],
            ),
            new self(
                code: 'ozon_cargo_delivery_acceptance_point',
                name: 'Доставка грузоместа до точки приёмки Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                accrualTypeNames: ['CrossDockDeliveryToAcceptancePoint'],
            ),
            new self(
                code: 'ozon_supply_shortage',
                name: 'Бронирование места (неполный состав) Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: [
                    'OperationMarketplaceServiceSupplyInboundCargoShortage',
                    'OperationMarketplaceServiceSupplyInboundSupplyShortage',
                ],
            ),
            new self(
                code: 'ozon_return_from_stock',
                name: 'Комплектация для вывоза продавцом Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: [
                    'MarketplaceServiceItemReturnFromStock',
                    'MarketplaceServiceSellerReturnsCargoAssortment',
                ],
                accrualTypeNames: ['SellerReturns'],
            ),
            new self(
                code: 'ozon_return_preparation_partner',
                name: 'Подготовка товара к вывозу партнёрами Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                accrualTypeNames: ['SellerReturnPreparationByPartner'],
            ),
            new self(
                code: 'ozon_return_export_delivery',
                name: 'Доставка вывоза Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                accrualTypeNames: ['SellerReturnDelivery'],
            ),
            new self(
                code: 'ozon_supply_additional',
                name: 'Обработка товара в грузоместе FBO Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['OperationMarketplaceSupplyAdditional'],
                operationTypes: [
                    'OperationMarketplaceSupplyExpirationDateProcessing',
                    'OperationMarketplaceSupplyDefectProcessing',
                    'OperationMarketplaceServiceProcessingSpoilageSurplus',
                    'Обработка сроков годности на FBO',
                    'Обработка брака с приемки',
                ],
                accrualTypeNames: ['SupplyInbound'],
            ),
            new self(
                code: 'ozon_supply_surplus',
                name: 'Обработка излишков поставки Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['OperationMarketplaceServiceSupplyInboundCargoSurplus'],
                operationTypes: ['OperationMarketplaceServiceSupplyInboundSupplySurplus'],
            ),
            new self(
                code: 'ozon_storage',
                name: 'Хранение на складе Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['OperationMarketplaceServiceStorage'],
                accrualTypeNames: ['Placements'],
            ),
            new self(
                code: 'ozon_temporary_storage',
                name: 'Временное хранение товара Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['MarketplaceServiceItemTemporaryStorage'],
                accrualTypeNames: ['TemporaryPlacement'],
            ),
            new self(
                code: 'ozon_logistic_pickup',
                name: 'Выезд за товаром (Pick-up) Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                serviceNames: [
                    'MarketplaceServiceItemPickup',
                    'MarketplaceServiceProductMovementFromWarehouse',
                ],
            ),
            new self(
                code: 'ozon_warehouse_movement',
                name: 'Перемещение между складами Ozon',
                widgetGroup: 'Услуги доставки и FBO',
                xlsxGroup: 'Услуги FBO',
                operationTypes: [
                    'MarketplaceServiceItemReplenishment',
                    'OperationMarketplaceWarehouseToWarehouseMovement',
                    'Перемещение товаров между складами Ozon',
                ],
                accrualTypeNames: ['Replenishment'],
            ),

            // =================================================================
            // Услуги партнёров
            // =================================================================
            new self(
                code: 'ozon_logistic_last_mile',
                name: 'Last mile Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                serviceNames: [
                    'MarketplaceServiceItemDelivToCustomer',
                    'MarketplaceServiceItemRedistributionLastMileCourier',
                ],
                accrualTypeNames: ['LastMileCourier', 'LastMile'],
            ),
            new self(
                code: 'ozon_return_pvz',
                name: 'Перевыставление возврата ПВЗ Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                serviceNames: ['MarketplaceServiceItemRedistributionReturnsPVZ'],
                operationTypes: ['SellerReturnsDeliveryToPickupPoint'],
                accrualTypeNames: ['PickUpPointReturnAcceptance'],
            ),
            new self(
                code: 'ozon_storage_partner',
                name: 'Временное хранение у партнёров Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                serviceNames: [
                    'MarketplaceServiceItemTemporaryStorageRedistribution',
                    'OperationMarketplaceItemTemporaryStorageRedistribution',
                ],
                operationTypes: ['Временное размещение товара партнерами'],
                accrualTypeNames: ['TemporaryPlacementsAgent'],
            ),
            new self(
                code: 'ozon_acquiring',
                name: 'Эквайринг Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                serviceNames: ['MarketplaceRedistributionOfAcquiringOperation'],
                accrualTypeNames: ['Acquiring'],
            ),
            new self(
                code: 'ozon_fulfillment',
                name: 'Сборка заказа Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                serviceNames: ['MarketplaceServiceItemFulfillment'],
                accrualTypeNames: ['Fulfillment'],
            ),
            new self(
                code: 'ozon_package_labor',
                name: 'Упаковка партнёрами Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['MarketplaceServiceItemPackageRedistribution'],
                operationTypes: ['OperationMarketplacePackageRedistribution'],
                accrualTypeNames: ['PackingFee'],
            ),
            new self(
                code: 'ozon_dropoff_apvz',
                name: 'Дропофф АПВЗ Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                serviceNames: ['MarketplaceServiceItemRedistributionDropOffApvz'],
                accrualTypeNames: ['Drop-Off Agent'],
            ),
            new self(
                code: 'ozon_cargo_handling_partner',
                name: 'Обработка грузоместа на точке отгрузки партнёрами Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                accrualTypeNames: ['CrossDockPartnerHandling'],
            ),
            new self(
                code: 'ozon_courier_delivery_partner',
                name: 'Доставка отправления до СЦ партнёрами Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                accrualTypeNames: ['CourierDeliveryReinvoice'],
            ),
            new self(
                code: 'ozon_courier_return_partner',
                name: 'Доставка возврата до СЦ партнёрами Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                accrualTypeNames: ['CourierDeliveryReinvoiceReturn'],
            ),
            new self(
                code: 'ozon_cargo_courier_delivery_partner',
                name: 'Доставка грузоместа до СЦ партнёрами Ozon',
                widgetGroup: 'Услуги партнёров',
                xlsxGroup: 'Услуги партнёров',
                accrualTypeNames: ['CargoCourierDeliveryReinvoice'],
            ),

            // =================================================================
            // Продвижение и реклама
            // =================================================================
            new self(
                code: 'ozon_cpc',
                name: 'Оплата за клик Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                serviceNames: ['OperationMarketplaceCostPerClick'],
                accrualTypeNames: ['PayPerClick'],
            ),
            new self(
                code: 'ozon_site_advertising',
                name: 'Реклама на сайте Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                operationTypes: ['OperationMarketplaceInternetSiteAdvertising'],
                accrualTypeNames: ['InternetSiteAdvertising'],
            ),
            new self(
                code: 'ozon_sending_push_notifications',
                name: 'Push-уведомления Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                operationTypes: ['OperationMarketplaceSendingPushNotifications'],
                accrualTypeNames: ['PushCampaign'],
            ),
            new self(
                code: 'ozon_premium_promotion',
                name: 'Продвижение Premium Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                serviceNames: ['MarketplaceServicePremiumPromotion'],
                operationTypes: [
                    'OperationSubscriptionPremium',
                    'OperationSubscriptionPremiumPlus',
                    'Подписка Premium Plus',
                ],
                accrualTypeNames: ['PremiumSubscription', 'PremiumCashbackPromotion'],
            ),
            new self(
                code: 'ozon_analytics_premium',
                name: 'Подписка Premium-аналитика Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                accrualTypeNames: ['AnalyticsPremium'],
            ),
            new self(
                code: 'ozon_analytics_plus',
                name: 'Подписка Аналитика Плюс Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                accrualTypeNames: ['AnalyticsPlus'],
            ),
            new self(
                code: 'ozon_premium_cashback',
                name: 'Бонусы продавца Premium Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                serviceNames: [
                    'MarketplaceServicePremiumCashbackIndividualPoints',
                    'MarketplaceServiceItemElectronicServicesPremiumCashbackIndividualPoints',
                    'OperationMarketplaceServicePremiumCashbackIndividualPoints',
                ],
                accrualTypeNames: ['PremiumCashbackIndividualPoints'],
            ),
            new self(
                code: 'ozon_reviews',
                name: 'Приобретение отзывов Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                serviceNames: [
                    'MarketplaceSaleReviewsItem',
                    'OperationMarketplaceAcceleratedProductReviews',
                    'MarketplaceServiceItemProductReviewsManagementSubscription',
                ],
                operationTypes: [
                    'OperationPointsForReviews',
                    'Баллы за отзывы',
                ],
                accrualTypeNames: ['AcceleratedReviewCollection', 'PointsForReviews', 'SaleReview', 'CustomerReviews'],
            ),
            new self(
                code: 'ozon_pin_review',
                name: 'Закрепление отзыва Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                // Ozon отдаёт обе формы написания одного типа; точный matcher должен знать обе.
                operationTypes: [
                    'OperationMarketplaceItemPinReview',
                    'OperationMarketPlaceItemPinReview',
                ],
                accrualTypeNames: ['ReviewsPin'],
            ),
            new self(
                code: 'ozon_seller_bonus',
                name: 'Бонусы продавца (рассылки) Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                operationTypes: [
                    'OperationMarketplaceServicePremiumCashbackBonusAccrual',
                    'Бонусы продавца - рассылка',
                ],
                accrualTypeNames: ['PremiumMailingCommission'],
            ),
            new self(
                code: 'ozon_customer_chat_points',
                name: 'Баллы в чате с покупателем',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                accrualTypeNames: ['CustomerChatPoints'],
            ),
            new self(
                code: 'ozon_marketing_action',
                name: 'Маркетинговые акции Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                serviceNames: ['MarketplaceMarketingActionCostItem'],
                operationTypes: ['OperationPromotionWithCostPerOrder'],
                accrualTypeNames: ['Promotion'],
            ),
            new self(
                code: 'ozon_marketing_action_operation',
                name: 'Маркетинговые акции по операциям Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                operationTypes: ['MarketplaceMarketingActionCostOperation'],
            ),
            new self(
                code: 'ozon_marketing_services_subscription',
                name: 'Подписка на маркетинговые сервисы Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                operationTypes: ['OperationMarketplaceSubscriptionMarketingServicesCost'],
            ),
            new self(
                code: 'ozon_marketing_services',
                name: 'Рекламные услуги Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                accrualTypeNames: ['Marketing'],
            ),
            new self(
                code: 'ozon_stars_membership',
                name: 'Звёздные товары Ozon',
                widgetGroup: 'Продвижение и реклама',
                xlsxGroup: 'Продвижение и реклама',
                serviceNames: ['ItemAgentServiceStarsMembership'],
                accrualTypeNames: ['StarsMembership'],
            ),

            // =================================================================
            // Другие услуги и штрафы
            // =================================================================
            new self(
                code: 'ozon_package_materials',
                name: 'Упаковочные материалы Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['MarketplaceServiceItemPackageMaterialsProvision'],
                operationTypes: ['OperationMarketplacePackageMaterialsProvision'],
                accrualTypeNames: ['PackageCost'],
            ),
            new self(
                code: 'ozon_additional_packaging_warehouse',
                name: 'Дополнительная упаковка на складе Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Услуги FBO',
                serviceNames: ['OperationMarketplaceItemAdditionalPackagingAtWarehouse'],
                accrualTypeNames: ['ItemPacking'],
            ),
            new self(
                code: 'ozon_disposal',
                name: 'Утилизация товара Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceServiceItemDisposalDetailed'],
                operationTypes: [
                    'DisposalReasonDamagedPackaging',
                    'DisposalReasonScattered',
                    'DisposalReasonFailedToPickupOnTime',
                ],
                accrualTypeNames: ['Disposal'],
            ),
            new self(
                code: 'ozon_ovh_processing',
                name: 'Дополнительная обработка ОВХ Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: [
                    'MarketplaceServiceVolumeWeightCharacsProcessing',
                    'OperationMarketplaceServiceVolumeWeightCharacsProcessing',
                ],
                accrualTypeNames: ['VolumeWeightCharacteristicsProcessing'],
            ),
            new self(
                code: 'ozon_penalty_undeliverable',
                name: 'Удержание за недовложение Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['OperationMarketplaceWithHoldingForUndeliverableGoods'],
                operationTypes: [
                    'DefectRateDetailed',
                    'OperationMarketplaceModerationFine',
                    'OperationModerationProhibitedContent',
                    'Модерация запрещённого контента',
                    'Обработка операционных ошибок продавца: отгрузка в нерекомендованный слот',
                ],
            ),
            new self(
                code: 'ozon_marking',
                name: 'Обязательная маркировка Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceServiceItemMarkingItems'],
            ),
            new self(
                code: 'ozon_original_label',
                name: 'Оригинальная этикетка Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['OperationLabelOriginal'],
                accrualTypeNames: ['LabelOriginal'],
            ),
            new self(
                code: 'ozon_brand_verified',
                name: 'Бейдж «Бренд проверен» Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['OperationLabelBrandVerified'],
                accrualTypeNames: ['LabelBrandVerified'],
            ),
            new self(
                code: 'ozon_stock_insurance',
                name: 'Страхование товара Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['InsuranceServiceSellerItem'],
                accrualTypeNames: ['StockInsurance'],
            ),
            new self(
                code: 'ozon_charity',
                name: 'Благотворительность Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['Charity'],
                accrualTypeNames: ['Charity'],
            ),
            new self(
                code: 'ozon_agency_fee',
                name: 'Агентская услуга 3PL Global Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['OperationMarketplaceAgencyFeeAggregator3PLGlobal'],
            ),
            new self(
                code: 'ozon_early_payment',
                name: 'Досрочная выплата Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['OperationMarketplaceServiceEarlyPaymentAccrual'],
                accrualTypeNames: ['EarlyPayment'],
            ),
            new self(
                code: 'ozon_flexible_payment',
                name: 'Гибкий график выплат Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceServiceItemFlexiblePaymentSchedule'],
                accrualTypeNames: ['FlexiblePayments'],
            ),
            new self(
                code: 'ozon_installment',
                name: 'Продажа в рассрочку Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceServiceItemInstallment'],
                accrualTypeNames: ['Installment'],
            ),
            new self(
                code: 'ozon_premium_correction',
                name: 'Корректировка премии Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['Корректировка суммы акта о премии'],
            ),
            new self(
                code: 'ozon_service_correction',
                name: 'Корректировка стоимости услуг Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['Корректировки стоимости услуг'],
                accrualTypeNames: ['RealizationReportCorrection'],
            ),
            new self(
                code: 'ozon_correction_point',
                name: 'Корректировка по операции Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceCorrectionPointOperation'],
            ),
            new self(
                code: 'ozon_seller_correction',
                name: 'Корректировка продавца Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceSellerCorrectionOperation'],
            ),
            new self(
                code: 'ozon_fines_prohibited_products',
                name: 'Штрафы за запрещённые товары Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['FinesProhibitedProducts'],
                accrualTypeNames: ['DefectFineProhibitedGoods'],
            ),
            new self(
                code: 'ozon_fines_shipment_delay',
                name: 'Штраф за просроченную отгрузку Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: [
                    'DefectFineShipmentDelay',
                    'Превышение индекса ошибок: просроченная отгрузка',
                ],
            ),
            new self(
                code: 'ozon_fines_shipment_delay_rated',
                name: 'Штраф за отгрузку в нерекомендованный слот Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectFineShipmentDelayRated'],
                // В справочнике by-day имя без «d» на конце: DefectFineShipmentDelayRate.
                accrualTypeNames: ['DefectFineShipmentDelayRate'],
            ),
            new self(
                code: 'ozon_fines_shipment_delay_rated_cancelled',
                name: 'Штраф за отмену отгрузки в нерекомендованный слот Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectFineShipmentDelayRatedCancelled'],
            ),
            new self(
                code: 'ozon_fines_cancellation',
                name: 'Штраф за отмену Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectFineCancellation'],
            ),
            new self(
                code: 'ozon_fines_incomplete',
                name: 'Штраф за недовложение Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectFineIncomplete'],
            ),
            new self(
                code: 'ozon_fines_wrong_item',
                name: 'Штраф за неверный товар Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectFineWrongItem'],
            ),
            new self(
                code: 'ozon_fines_customer_complaint',
                name: 'Жалобы покупателей Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                accrualTypeNames: ['DefectFineComplaint'],
            ),
            new self(
                code: 'ozon_defect_rate_shipment_delay',
                name: 'Индекс ошибок: просроченная отгрузка Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectRateShipmentDelay'],
            ),
            new self(
                code: 'ozon_defect_rate_incomplete',
                name: 'Индекс ошибок: недовложение Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectRateIncomplete'],
            ),
            new self(
                code: 'ozon_defect_rate_wrong_item',
                name: 'Индекс ошибок: неверный товар Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectRateWrongItem'],
            ),
            new self(
                code: 'ozon_defect_rate_cancellation',
                name: 'Индекс ошибок: отмена Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                operationTypes: ['DefectRateCancellation'],
            ),
            new self(
                code: 'ozon_defect_rate_fine',
                name: 'Превышение индекса ошибок Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                accrualTypeNames: ['DefectFineErrors'],
            ),
            new self(
                code: 'ozon_service_fee_rfbs',
                name: 'Сервисный сбор RFBS Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                serviceNames: ['MarketplaceServiceItemServiceFeeRFBS'],
                accrualTypeNames: ['RfbsServiceFee'],
            ),
            new self(
                code: 'ozon_shipment_time_fee',
                name: 'Сбор за увеличенное время на отгрузку',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
                accrualTypeNames: ['PenaltyFeeShipmentTimeExceeded'],
            ),
            new self(
                code: 'ozon_other_service',
                name: 'Прочие услуги Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Другие услуги и штрафы',
            ),

            // =================================================================
            // Компенсации и декомпенсации (xlsx) / Другие услуги и штрафы (widget)
            // =================================================================
            new self(
                code: 'ozon_compensation',
                name: 'Компенсации и декомпенсации Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Компенсации и декомпенсации',
                operationTypes: ['AccrualInternalClaim'],
                accrualTypeNames: ['ItemCompensation', 'Compensation'],
            ),
            new self(
                code: 'ozon_partial_compensation_to_client',
                name: 'Частичная компенсация клиенту Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Компенсации и декомпенсации',
                operationTypes: ['OperationMarketplaceServicePartialCompensationToClient'],
            ),
            new self(
                code: 'ozon_decompensation',
                name: 'Декомпенсация Ozon',
                widgetGroup: 'Другие услуги и штрафы',
                xlsxGroup: 'Компенсации и декомпенсации',
            ),
        ];

        return $cache;
    }

    // -------------------------------------------------------------------------
    // Lookup by code
    // -------------------------------------------------------------------------

    /**
     * @return array<string, OzonCostCategory> code => category
     */
    public static function byCode(): array
    {
        /** @var array<string, OzonCostCategory>|null $map */
        static $map = null;

        if (null === $map) {
            $map = [];
            foreach (self::all() as $c) {
                $map[$c->code] = $c;
            }
        }

        return $map;
    }

    public static function findByCode(string $code): ?self
    {
        return self::byCode()[$code] ?? null;
    }

    /**
     * Коды, за которыми стоит известная услуга: весь каталог, кроме легаси-корзины
     * `ozon_other_service`, куда v3-путь сваливал неизвестные услуги. Затрата с
     * кодом вне этого списка — нераспознанная (в том числе `ozon_unknown_<type_id>`
     * из by-day): её блокирует preflight финального закрытия и не берёт
     * оперативное.
     *
     * @return list<string>
     */
    public static function recognizedCodes(): array
    {
        return array_values(array_diff(array_keys(self::byCode()), ['ozon_other_service']));
    }

    // -------------------------------------------------------------------------
    // Lookup by service name (services[].name in Ozon API)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, OzonCostCategory> serviceName => category
     */
    private static function serviceNameIndex(): array
    {
        /** @var array<string, OzonCostCategory>|null $index */
        static $index = null;

        if (null === $index) {
            $index = [];
            foreach (self::all() as $c) {
                foreach ($c->serviceNames as $name) {
                    $index[$name] = $c;
                }
            }
        }

        return $index;
    }

    public static function findByServiceName(string $serviceName): ?self
    {
        return self::serviceNameIndex()[$serviceName] ?? null;
    }

    // -------------------------------------------------------------------------
    // Lookup by operation type (operation_type / operation_type_name)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, OzonCostCategory> operationType => category
     */
    private static function operationTypeIndex(): array
    {
        /** @var array<string, OzonCostCategory>|null $index */
        static $index = null;

        if (null === $index) {
            $index = [];
            foreach (self::all() as $c) {
                foreach ($c->operationTypes as $opType) {
                    $index[$opType] = $c;
                }
            }
        }

        return $index;
    }

    public static function findByOperationType(string $operationType): ?self
    {
        return self::operationTypeIndex()[$operationType] ?? null;
    }

    // -------------------------------------------------------------------------
    // Lookup by accrual type name (/v1/finance/accrual/types)
    // -------------------------------------------------------------------------

    /**
     * Отдельный индекс, а не общий с `serviceNames`: там имена сервисов снятого
     * v3 («MarketplaceServiceItemDirectFlowLogistic»), здесь короткие имена
     * справочника by-day («Logistic»). Складывать два поколения в один индекс —
     * значит однажды получить коллизию и разложить услугу не в ту категорию.
     *
     * @return array<string, OzonCostCategory> accrualTypeName => category
     */
    private static function accrualTypeNameIndex(): array
    {
        /** @var array<string, OzonCostCategory>|null $index */
        static $index = null;

        if (null === $index) {
            $index = [];
            foreach (self::all() as $c) {
                foreach ($c->accrualTypeNames as $typeName) {
                    $index[$typeName] = $c;
                }
            }
        }

        return $index;
    }

    public static function findByAccrualTypeName(string $typeName): ?self
    {
        return self::accrualTypeNameIndex()[$typeName] ?? null;
    }
}
