<?php

declare(strict_types=1);

namespace App\Ingestion\Application\Source\Ozon;

final class OzonResourceType
{
    public const ACCRUAL_POSTINGS = 'ozon_finance_accrual_postings';
    public const ACCRUAL_BY_DAY = 'ozon_finance_accrual_by_day';
    public const ACCRUAL_TYPES = 'ozon_finance_accrual_types';

    /**
     * Заказы. Схема — часть идентификатора ресурса, а не поле payload'а:
     * наборы статусов у FBO и FBS разные, и смешивать их в одном курсоре
     * значило бы терять инкремент одной схемы при обходе другой.
     */
    public const ORDERS_FBO = 'ozon_orders_fbo';
    public const ORDERS_FBS = 'ozon_orders_fbs';

    /**
     * Сырьё почасового перепроса статусов. Отдельный тип, потому что это не
     * поток заказов: маппера у него нет и нормализация к нему не применяется —
     * запись существует ради аудита ответа маркетплейса.
     */
    public const ORDER_STATUS_REFRESH = 'ozon_order_status_refresh';

    public const PERFORMANCE_CAMPAIGNS = 'ozon_performance_campaigns';
    public const PERFORMANCE_SKU_CAMPAIGN_OBJECTS = 'ozon_performance_sku_campaign_objects';
    public const PERFORMANCE_SEARCH_PROMO_PRODUCTS = 'ozon_performance_search_promo_products';
    public const PERFORMANCE_SKU_PRODUCT_STATISTICS = 'ozon_performance_sku_product_statistics';
    public const PERFORMANCE_SEARCH_PROMO_STATISTICS = 'ozon_performance_search_promo_statistics';

    /** Отчёты по заказам «Оплаты за заказ» внутри PERFORMANCE_SEARCH_PROMO_STATISTICS — часть external_id. */
    public const ORDERS_REPORT_SEARCH_PROMO = 'orders';
    public const ORDERS_REPORT_ALL_SKU_PROMO = 'all-sku-orders';
    public const PERFORMANCE_EXPENSE_STATISTICS = 'ozon_performance_expense_statistics';
}
