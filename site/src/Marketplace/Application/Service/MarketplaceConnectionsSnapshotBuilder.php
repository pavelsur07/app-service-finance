<?php

declare(strict_types=1);

namespace App\Marketplace\Application\Service;

use App\Marketplace\Application\DTO\Internal\ActiveConnectionCredentials;
use App\Marketplace\Application\DTO\Internal\ConnectionConfig;
use App\Marketplace\Application\DTO\Internal\MarketplaceConnectionsSnapshot;
use App\Marketplace\Enum\MarketplaceConnectionType;

/**
 * Снимок активных Ozon-кабинетов для сервисов `services/`
 * (`services/_contracts/marketplace-connections/v1`).
 *
 * Кабинет — компания: seller- и performance-подключение одной компании дают
 * один элемент. `connection_ref` — id seller-подключения, при его отсутствии —
 * id performance: новое подключение получает новый ref, и сервис не смешает
 * данные другого кабинета со старым журналом. Кабинет без пригодных ключей не
 * выдаётся — ему нечего грузить.
 */
final readonly class MarketplaceConnectionsSnapshotBuilder
{
    public const PROVIDER = 'ozon';

    /** Ресурсы первой волны ozon-fetcher (`services/ozon-fetcher/docs/ozon-api.md`). */
    public const SELLER_RESOURCE_TYPES = [
        'ozon.finance.accrual-by-day',
        'ozon.finance.accrual-types',
        'ozon.finance.realization',
        'ozon.finance.mutual-settlement',
        // Баланс дня: долг Ozon и выплаты (`docs/tasks/ozon-finance-balance/plan.md`).
        'ozon.finance.balance',
    ];

    /**
     * Отправления FBO/FBS (`docs/tasks/ozon-orders-posting-list/stages/stage-1.md`):
     * включаются по списку компаний — сначала один кабинет, затем все.
     */
    public const ORDERS_RESOURCE_TYPES = ['ozon.orders.fbo', 'ozon.orders.fbs'];

    /**
     * Начисления по отправлениям (`docs/tasks/marketplace-data-ingestion/stages/ozon-3-accrual-postings.md`):
     * номера берутся из заказов, поэтому ресурс выдаётся только кабинетам с заказами.
     */
    public const ACCRUAL_POSTINGS_RESOURCE_TYPE = 'ozon.finance.accrual-postings';

    /**
     * Каталог товаров — снимок дня (`docs/tasks/marketplace-data-ingestion/stages/ozon-4-products.md`):
     * список товаров и подробности по нему; включается по списку компаний.
     */
    public const PRODUCTS_RESOURCE_TYPES = ['ozon.products.list', 'ozon.products.info'];

    /**
     * Остатки — снимок дня 05:00 (`docs/tasks/marketplace-data-ingestion/stages/ozon-5-stocks.md`); конец
     * недели — снимок понедельника («неделя готова» в понедельник 06:00); включается по списку компаний.
     */
    public const STOCKS_RESOURCE_TYPES = ['ozon.stocks'];

    /**
     * Снимки цен и остатков по складам 05:00 (`docs/tasks/marketplace-data-ingestion/stages/ozon-8-prices-warehouse-stocks.md`);
     * включаются по списку компаний. Остатки по складам берут SKU из снимка остатков дня — только вместе с STOCKS_RESOURCE_TYPES.
     */
    public const PRICES_RESOURCE_TYPE = 'ozon.prices';
    public const WAREHOUSE_STOCKS_RESOURCE_TYPE = 'ozon.stocks.warehouses';

    /**
     * Поисковая аналитика Premium по товарам (`docs/tasks/marketplace-data-ingestion/stages/ozon-9-search-analytics.md`):
     * сводка и топ запросов по SKU за день; SKU — из снимка остатков, поэтому только вместе с STOCKS_RESOURCE_TYPES.
     */
    public const SEARCH_ANALYTICS_RESOURCE_TYPES = ['ozon.analytics.queries', 'ozon.analytics.queries.details'];

    /**
     * Воронка продаж по товарам (`docs/tasks/marketplace-funnel/TASK.md`): показы, переходы в карточку, корзины по SKU за день.
     * Выдаётся тем же компаниям, что поисковая аналитика; кабинет без нужного тарифа Ozon сервис пропускает сам.
     */
    public const FUNNEL_RESOURCE_TYPE = 'ozon.analytics.funnel';

    /** Возвраты и отмены построчно (`docs/tasks/marketplace-data-ingestion/stages/ozon-10-returns.md`); по списку компаний. */
    public const RETURNS_RESOURCE_TYPE = 'ozon.returns';

    /**
     * Снимки акций, поставок в пути, кластеров и складов 05:00
     * (`docs/tasks/marketplace-data-ingestion/stages/ozon-11-actions-supplies-clusters.md`); по списку компаний.
     */
    public const REFERENCE_RESOURCE_TYPES = ['ozon.actions', 'ozon.supplies', 'ozon.clusters'];

    /** Значение списка компаний: все кабинеты с ключом seller. */
    public const ORDERS_ALL_COMPANIES = '*';

    /**
     * Отчёты по товарам кампаний (`docs/tasks/marketplace-data-ingestion/stages/ozon-7-ads-reports.md`):
     * за вчера и хвост 14 дней, отчёты по заказам «Оплаты за заказ» по дням; только компаниям с рекламой (ADS_RESOURCE_TYPES), по списку компаний.
     * До этапа 7 `ozon.ads.statistics` выдавался всем кабинетам с performance, сервис его не грузил.
     */
    public const ADS_REPORTS_RESOURCE_TYPES = ['ozon.ads.statistics', 'ozon.ads.statistics.tail', 'ozon.ads.statistics.orders'];

    /**
     * Реклама: кампании, расход и дневная статистика (`docs/tasks/marketplace-data-ingestion/stages/ozon-6-ads-sync.md`);
     * только с ключом performance, включается по списку компаний.
     */
    public const ADS_RESOURCE_TYPES = ['ozon.ads.campaigns', 'ozon.ads.expense', 'ozon.ads.daily'];

    /**
     * @param list<string> $ordersCompanyIds компании, которым выдаются ресурсы
     *                                       заказов; ['*'] — всем, [] — никому
     * @param list<string> $accrualPostingsCompanyIds то же для начислений по отправлениям
     *                                                (из тех, кому выданы заказы)
     * @param list<string> $productsCompanyIds то же для каталога товаров
     * @param list<string> $stocksCompanyIds то же для остатков
     * @param list<string> $adsCompanyIds то же для рекламы (ключ performance)
     * @param list<string> $adsReportsCompanyIds то же для отчётов по товарам (из тех, кому выдана реклама)
     * @param list<string> $snapshotsCompanyIds то же для снимков цен и остатков по складам
     * @param list<string> $searchAnalyticsCompanyIds то же для поисковой аналитики (только с остатками) и воронки продаж
     * @param list<string> $returnsCompanyIds то же для возвратов
     * @param list<string> $referenceCompanyIds то же для снимков акций, поставок и кластеров
     */
    public function __construct(
        private array $ordersCompanyIds = [],
        private array $accrualPostingsCompanyIds = [],
        private array $productsCompanyIds = [],
        private array $stocksCompanyIds = [],
        private array $adsCompanyIds = [],
        private array $adsReportsCompanyIds = [],
        private array $snapshotsCompanyIds = [],
        private array $searchAnalyticsCompanyIds = [],
        private array $returnsCompanyIds = [],
        private array $referenceCompanyIds = [],
    ) {
    }

    /**
     * @param list<ActiveConnectionCredentials> $rows
     */
    public function build(array $rows, \DateTimeImmutable $generatedAt): MarketplaceConnectionsSnapshot
    {
        /** @var array<string, array{seller: ?ActiveConnectionCredentials, performance: ?ActiveConnectionCredentials}> $byCompany */
        $byCompany = [];
        foreach ($rows as $row) {
            $slot = MarketplaceConnectionType::PERFORMANCE === $row->type ? 'performance' : 'seller';
            $byCompany[$row->companyId] ??= ['seller' => null, 'performance' => null];
            $byCompany[$row->companyId][$slot] ??= $row;
        }

        $connections = [];
        foreach ($byCompany as $companyId => $pair) {
            $config = $this->config((string) $companyId, $pair['seller'], $pair['performance']);
            if (null !== $config) {
                $connections[] = $config;
            }
        }

        usort($connections, static fn (ConnectionConfig $a, ConnectionConfig $b): int => $a->connectionRef <=> $b->connectionRef);

        return new MarketplaceConnectionsSnapshot($generatedAt, $connections);
    }

    private function config(string $companyId, ?ActiveConnectionCredentials $seller, ?ActiveConnectionCredentials $performance): ?ConnectionConfig
    {
        $sellerCredentials = null !== $seller && self::usable($seller)
            ? ['client_id' => (string) $seller->clientId, 'api_key' => (string) $seller->secret]
            : null;
        $performanceCredentials = null !== $performance && self::usable($performance)
            ? ['client_id' => (string) $performance->clientId, 'client_secret' => (string) $performance->secret]
            : null;

        if (null === $sellerCredentials && null === $performanceCredentials) {
            return null;
        }

        $anchor = $seller ?? $performance;
        \assert(null !== $anchor);

        $updatedAt = $anchor->updatedAt;
        if (null !== $seller && null !== $performance && $performance->updatedAt > $updatedAt) {
            $updatedAt = $performance->updatedAt;
        }

        return new ConnectionConfig(
            connectionRef: $anchor->connectionId,
            companyId: $companyId,
            provider: self::PROVIDER,
            updatedAt: $updatedAt,
            seller: $sellerCredentials,
            performance: $performanceCredentials,
            resourceTypes: [
                ...(null !== $sellerCredentials ? self::SELLER_RESOURCE_TYPES : []),
                ...(null !== $sellerCredentials && self::listed($this->ordersCompanyIds, $companyId) ? self::ORDERS_RESOURCE_TYPES : []),
                ...(null !== $sellerCredentials && self::listed($this->ordersCompanyIds, $companyId) && self::listed($this->accrualPostingsCompanyIds, $companyId)
                    ? [self::ACCRUAL_POSTINGS_RESOURCE_TYPE] : []),
                ...(null !== $sellerCredentials && self::listed($this->productsCompanyIds, $companyId) ? self::PRODUCTS_RESOURCE_TYPES : []),
                ...(null !== $sellerCredentials && self::listed($this->stocksCompanyIds, $companyId) ? self::STOCKS_RESOURCE_TYPES : []),
                ...(null !== $sellerCredentials && self::listed($this->snapshotsCompanyIds, $companyId) ? [self::PRICES_RESOURCE_TYPE] : []),
                ...(null !== $sellerCredentials && self::listed($this->stocksCompanyIds, $companyId) && self::listed($this->snapshotsCompanyIds, $companyId)
                    ? [self::WAREHOUSE_STOCKS_RESOURCE_TYPE] : []),
                ...(null !== $sellerCredentials && self::listed($this->stocksCompanyIds, $companyId) && self::listed($this->searchAnalyticsCompanyIds, $companyId)
                    ? self::SEARCH_ANALYTICS_RESOURCE_TYPES : []),
                ...(null !== $sellerCredentials && self::listed($this->searchAnalyticsCompanyIds, $companyId) ? [self::FUNNEL_RESOURCE_TYPE] : []),
                ...(null !== $sellerCredentials && self::listed($this->returnsCompanyIds, $companyId) ? [self::RETURNS_RESOURCE_TYPE] : []),
                ...(null !== $sellerCredentials && self::listed($this->referenceCompanyIds, $companyId) ? self::REFERENCE_RESOURCE_TYPES : []),
                ...(null !== $performanceCredentials && self::listed($this->adsCompanyIds, $companyId) ? self::ADS_RESOURCE_TYPES : []),
                ...(null !== $performanceCredentials && self::listed($this->adsCompanyIds, $companyId) && self::listed($this->adsReportsCompanyIds, $companyId)
                    ? self::ADS_REPORTS_RESOURCE_TYPES : []),
            ],
        );
    }

    /**
     * @param list<string> $companyIds
     */
    private static function listed(array $companyIds, string $companyId): bool
    {
        return \in_array(self::ORDERS_ALL_COMPANIES, $companyIds, true)
            || \in_array($companyId, $companyIds, true);
    }

    private static function usable(ActiveConnectionCredentials $row): bool
    {
        return null !== $row->clientId && '' !== trim($row->clientId)
            && null !== $row->secret && '' !== trim($row->secret);
    }
}
