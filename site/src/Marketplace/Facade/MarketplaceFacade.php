<?php

declare(strict_types=1);

namespace App\Marketplace\Facade;

use App\Marketplace\Application\DTO\ListingsFilter;
use App\Marketplace\Application\RecordConnectionAuthResultAction;
use App\Marketplace\DTO\ActiveListingDTO;
use App\Marketplace\DTO\AdvertisingCostDTO;
use App\Marketplace\DTO\CostData;
use App\Marketplace\DTO\ListingMetaPageDTO;
use App\Marketplace\DTO\OrderDTO;
use App\Marketplace\DTO\ReturnData;
use App\Marketplace\DTO\SaleData;
use App\Marketplace\Enum\MarketplaceConnectionType;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Infrastructure\Query\BrokenConnectionsQuery;
use App\Marketplace\Infrastructure\Query\CostCategoriesQuery;
use App\Marketplace\Infrastructure\Query\ListingCostAggregateQuery;
use App\Marketplace\Infrastructure\Query\ListingMetaQuery;
use App\Marketplace\Infrastructure\Query\ListingReturnAggregateQuery;
use App\Marketplace\Infrastructure\Query\ListingRevenueWithSppQuery;
use App\Marketplace\Infrastructure\Query\ListingSalesAggregateQuery;
use App\Marketplace\Infrastructure\Query\MarketplaceCredentialsQuery;
use App\Marketplace\Infrastructure\Query\MarketplaceListingsQuery;
use App\Marketplace\Inventory\CostPriceResolverInterface;
use App\Marketplace\Inventory\Infrastructure\Query\CostPriceByListingsOnDateQuery;
use App\Marketplace\Ozon\Infrastructure\Query\ActiveOzonConnectionsQuery;
use App\Marketplace\Ozon\Infrastructure\Query\ActiveOzonPerformanceConnectionsQuery;
use App\Marketplace\Repository\MarketplaceAdvertisingCostRepositoryInterface;
use App\Marketplace\Repository\MarketplaceListingRepository;
use App\Marketplace\Repository\MarketplaceOrderRepositoryInterface;
use App\Marketplace\Wildberries\Application\Action\RefreshWbListingCatalogAction;
use App\Marketplace\Wildberries\Infrastructure\Query\ActiveWbConnectionsQuery;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

final readonly class MarketplaceFacade
{
    public function __construct(
        private MarketplaceAdvertisingCostRepositoryInterface $advertisingCostRepository,
        private MarketplaceOrderRepositoryInterface $orderRepository,
        private MarketplaceListingRepository $listingRepository,
        private Connection $connection,
        private CostPriceResolverInterface $costPriceResolver,
        private CostCategoriesQuery $costCategoriesQuery,
        private ListingSalesAggregateQuery $salesAggregateQuery,
        private ListingReturnAggregateQuery $returnAggregateQuery,
        private ListingCostAggregateQuery $costAggregateQuery,
        private ListingMetaQuery $listingMetaQuery,
        private MarketplaceCredentialsQuery $credentialsQuery,
        private ActiveOzonConnectionsQuery $activeOzonConnectionsQuery,
        private ActiveOzonPerformanceConnectionsQuery $activeOzonPerformanceConnectionsQuery,
        private ActiveWbConnectionsQuery $activeWbConnectionsQuery,
        private RefreshWbListingCatalogAction $refreshWbListingCatalogAction,
        private RecordConnectionAuthResultAction $recordConnectionAuthResultAction,
        private BrokenConnectionsQuery $brokenConnectionsQuery,
        private CostPriceByListingsOnDateQuery $costPriceByListingsOnDateQuery,
        private MarketplaceListingsQuery $listingsQuery,
        private ListingRevenueWithSppQuery $revenueWithSppQuery,
    ) {
    }

    /**
     * Уже загруженные пакеты сохраняют привязку к кабинету при остановке новых загрузок.
     *
     * @param list<string> $refs
     *
     * @return array<string,string>
     */
    public function sellerCompaniesForBatches(array $refs): array
    {
        $ids = array_filter($refs, static fn (string $ref): bool => \Ramsey\Uuid\Uuid::isValid($ref));
        if ([] === $ids) {
            return [];
        }

        return $this->connection->fetchAllKeyValue(
            "SELECT id, company_id FROM marketplace_connections WHERE id IN (?)
             AND marketplace IN ('ozon', 'wildberries') AND connection_type = 'seller'
             AND (is_active OR paused_by_module)",
            [array_values($ids)], [ArrayParameterType::STRING],
        );
    }

    /**
     * Отметить, что маркетплейс отверг ключ подключения.
     *
     * Точка входа для модуля Ingestion: обработчик синхронизации знает про
     * 401/403 первым, но не имеет права трогать сущности чужого модуля.
     *
     * @return bool true — подключение ТОЛЬКО ЧТО перешло в состояние
     *              «ключ не принимается»; вызывающий пишет по этому событию
     *              один агрегированный `error`, а не по каждому отказу
     */
    public function recordConnectorAuthFailure(string $companyId, string $connectionId): bool
    {
        Assert::uuid($companyId);
        Assert::uuid($connectionId);

        return $this->recordConnectionAuthResultAction->recordFailure($companyId, $connectionId);
    }

    /**
     * Отметить успешное обращение к API: серия отказов оборвана.
     *
     * @return bool true — подключение ТОЛЬКО ЧТО восстановилось
     */
    public function recordConnectorAuthSuccess(string $companyId, string $connectionId): bool
    {
        Assert::uuid($companyId);
        Assert::uuid($connectionId);

        return $this->recordConnectionAuthResultAction->recordSuccess($companyId, $connectionId);
    }

    /**
     * Подключения компании, чей ключ перестал приниматься.
     *
     * `marketplaceName` отдаётся вместе с кодом намеренно: читатели —
     * Twig-шаблоны кабинета, и разворачивать enum в них значило бы тащить
     * класс чужого модуля в разметку.
     *
     * @return array<int, array{
     *     connectionId: string,
     *     marketplace: string,
     *     marketplaceName: string,
     *     connectionType: string,
     *     authFailedAt: ?\DateTimeImmutable
     * }>
     */
    public function getBrokenConnections(string $companyId): array
    {
        Assert::uuid($companyId);

        return array_map(
            static fn (array $row): array => [
                'connectionId' => $row['id'],
                'marketplace' => $row['marketplace'],
                'marketplaceName' => MarketplaceType::tryFrom($row['marketplace'])?->getDisplayName() ?? $row['marketplace'],
                'connectionType' => $row['connection_type'],
                'authFailedAt' => null === $row['auth_failed_at']
                    ? null
                    : new \DateTimeImmutable($row['auth_failed_at']),
            ],
            $this->brokenConnectionsQuery->execute($companyId),
        );
    }

    /**
     * Подписи кабинетов для отчётов нового контура: `connection_ref` (id подключения) → подпись.
     *
     * Подпись — название магазина; без него — «Ozon · Client-Id» или имя площадки. Подключения нет
     * у компании (удалено, чужое, мусорный id) — «Нет подключения · хвост id», без данных о нём.
     * Совпавшие подписи различаются хвостом id. Порядок — по площадке, затем по подписи; удалённые в конце.
     *
     * @param list<string> $connectionIds
     *
     * @return array<string, array{label: string, marketplace: ?string, named: bool}> marketplace —
     *                                                                                имя площадки, null — удалён
     */
    public function getConnectionLabels(string $companyId, array $connectionIds): array
    {
        Assert::uuid($companyId);
        $connectionIds = array_values(array_unique($connectionIds));
        // строго 8-4-4-4-12: Uuid::isValid() пропускает «urn:uuid:…» и «{…}», на них uuid-колонка роняет запрос
        $ids = array_values(array_filter($connectionIds, static fn (string $id): bool => 1 === preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id)));

        $known = [];
        if ([] !== $ids) {
            foreach ($this->connection->fetchAllAssociative(
                'SELECT id, marketplace, client_id, name FROM marketplace_connections WHERE company_id = :company AND id IN (:ids)',
                ['company' => $companyId, 'ids' => $ids],
                ['ids' => ArrayParameterType::STRING],
            ) as $row) {
                $known[strtolower((string) $row['id'])] = $row;
            }
        }

        $tail = static fn (string $id): string => mb_substr(str_replace('-', '', $id), -4);
        $labels = [];
        foreach ($connectionIds as $id) {
            $row = $known[strtolower($id)] ?? null;
            if (null === $row) {
                $labels[$id] = ['label' => 'Нет подключения · '.$tail($id), 'marketplace' => null, 'named' => false];
                continue;
            }
            $type = MarketplaceType::tryFrom((string) $row['marketplace']);
            $marketplace = $type?->getDisplayName() ?? (string) $row['marketplace'];
            $name = trim((string) ($row['name'] ?? ''));
            $clientId = trim((string) ($row['client_id'] ?? ''));
            $label = match (true) {
                '' !== $name => $name,
                MarketplaceType::OZON === $type && '' !== $clientId => $marketplace.' · '.$clientId,
                default => $marketplace,
            };
            $labels[$id] = ['label' => $label, 'marketplace' => $marketplace, 'named' => '' !== $name];
        }

        $counts = array_count_values(array_map(static fn (array $l): string => $l['label'], array_filter($labels, static fn (array $l): bool => null !== $l['marketplace'])));
        foreach ($labels as $id => $l) {
            if (null !== $l['marketplace'] && $counts[$l['label']] > 1) {
                $labels[$id]['label'] .= ' · '.$tail($id);
            }
        }

        uasort($labels, static fn (array $a, array $b): int => [null === $a['marketplace'], $a['marketplace'], mb_strtolower($a['label'])]
            <=> [null === $b['marketplace'], $b['marketplace'], mb_strtolower($b['label'])]);

        return $labels;
    }

    /**
     * Публичный безопасный контракт для активных Ozon SELLER-подключений.
     *
     * @return array<int, array{
     *     connectionId: string,
     *     companyId: string,
     *     marketplace: string,
     *     connectionType: string,
     *     clientId: ?string
     * }>
     */
    public function getActiveOzonSellerConnections(?string $companyId = null): array
    {
        if (null !== $companyId) {
            Assert::uuid($companyId);
        }

        $rows = $this->activeOzonConnectionsQuery->execute($companyId);

        return array_map(
            static fn (array $row): array => [
                'connectionId' => $row['id'],
                'companyId' => $row['company_id'],
                'marketplace' => MarketplaceType::OZON->value,
                'connectionType' => MarketplaceConnectionType::SELLER->value,
                'clientId' => $row['client_id'],
            ],
            $rows,
        );
    }

    /**
     * Публичный безопасный контракт для активных Ozon PERFORMANCE-подключений.
     *
     * @return array<int, array{
     *     connectionId: string,
     *     companyId: string,
     *     marketplace: string,
     *     connectionType: string,
     *     clientId: ?string
     * }>
     */
    public function getActiveOzonPerformanceConnections(?string $companyId = null): array
    {
        if (null !== $companyId) {
            Assert::uuid($companyId);
        }

        $rows = $this->activeOzonPerformanceConnectionsQuery->execute($companyId);

        return array_map(
            static fn (array $row): array => [
                'connectionId' => $row['id'],
                'companyId' => $row['company_id'],
                'marketplace' => MarketplaceType::OZON->value,
                'connectionType' => MarketplaceConnectionType::PERFORMANCE->value,
                'clientId' => $row['client_id'],
            ],
            $rows,
        );
    }

    /**
     * @return array<int, array{
     *     connectionId: string,
     *     companyId: string,
     *     marketplace: string,
     *     connectionType: string
     * }>
     */
    public function getActiveWbSellerConnections(?string $companyId = null): array
    {
        if (null !== $companyId) {
            Assert::uuid($companyId);
        }

        return array_map(
            static fn (array $row): array => [
                'connectionId' => $row['connection_id'],
                'companyId' => $row['company_id'],
                'marketplace' => MarketplaceType::WILDBERRIES->value,
                'connectionType' => MarketplaceConnectionType::SELLER->value,
            ],
            $this->activeWbConnectionsQuery->execute($companyId),
        );
    }

    /**
     * Получить учётные данные подключения к API маркетплейса.
     *
     * Используется кросс-модульно (например, из MarketplaceAds для получения
     * credentials к Performance API).
     *
     * @return array{api_key: string, client_id: ?string}|null
     */
    public function getConnectionCredentials(
        string $companyId,
        MarketplaceType $marketplace,
        MarketplaceConnectionType $connectionType,
        ?string $connectionRef = null,
    ): ?array {
        if (null !== $connectionRef) {
            Assert::uuid($connectionRef);
        }

        return $this->credentialsQuery->getCredentials($companyId, $marketplace, $connectionType, $connectionRef);
    }

    /**
     * @return AdvertisingCostDTO[]
     */
    public function getAdvertisingCostsForListingAndDate(
        string $companyId,
        string $listingId,
        \DateTimeImmutable $date,
    ): array {
        $results = $this->advertisingCostRepository->findByListingAndDate(
            $companyId,
            $listingId,
            $date,
        );

        return array_map(AdvertisingCostDTO::fromEntity(...), $results);
    }

    /**
     * @return OrderDTO[]
     */
    public function getOrdersForListingAndDate(
        string $companyId,
        string $listingId,
        \DateTimeImmutable $date,
    ): array {
        $results = $this->orderRepository->findByListingAndDate(
            $companyId,
            $listingId,
            $date,
        );

        return array_map(OrderDTO::fromEntity(...), $results);
    }

    /**
     * @return SaleData[]
     */
    public function getSalesForListingAndDate(
        string $companyId,
        string $listingId,
        \DateTimeImmutable $date,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.marketplace, s.external_order_id, s.sale_date, s.quantity,
                    s.price_per_unit, s.total_revenue, s.cost_price, s.raw_data,
                    l.marketplace_sku
             FROM marketplace_sales s
             JOIN marketplace_listings l ON s.listing_id = l.id
             WHERE s.company_id = :companyId
               AND s.listing_id = :listingId
               AND s.sale_date = :date',
            [
                'companyId' => $companyId,
                'listingId' => $listingId,
                'date' => $date->format('Y-m-d'),
            ],
        );

        return array_map(static fn (array $row) => new SaleData(
            marketplace: MarketplaceType::from($row['marketplace']),
            externalOrderId: $row['external_order_id'],
            saleDate: new \DateTimeImmutable($row['sale_date']),
            marketplaceSku: $row['marketplace_sku'],
            quantity: (int) $row['quantity'],
            pricePerUnit: $row['price_per_unit'],
            totalRevenue: $row['total_revenue'],
            rawData: null !== $row['raw_data'] ? json_decode($row['raw_data'], true) : null,
        ), $rows);
    }

    /**
     * @return ReturnData[]
     */
    public function getReturnsForListingAndDate(
        string $companyId,
        string $listingId,
        \DateTimeImmutable $date,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.marketplace, r.return_date, r.quantity, r.refund_amount,
                    r.return_reason, l.marketplace_sku
             FROM marketplace_returns r
             JOIN marketplace_listings l ON r.listing_id = l.id
             WHERE r.company_id = :companyId
               AND r.listing_id = :listingId
               AND r.return_date = :date',
            [
                'companyId' => $companyId,
                'listingId' => $listingId,
                'date' => $date->format('Y-m-d'),
            ],
        );

        return array_map(static fn (array $row) => new ReturnData(
            marketplace: MarketplaceType::from($row['marketplace']),
            marketplaceSku: $row['marketplace_sku'],
            returnDate: new \DateTimeImmutable($row['return_date']),
            quantity: (int) $row['quantity'],
            refundAmount: $row['refund_amount'],
            returnReason: $row['return_reason'],
        ), $rows);
    }

    /**
     * @return CostData[]
     */
    public function getCostsForListingAndDate(
        string $companyId,
        string $listingId,
        \DateTimeImmutable $date,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.marketplace, c.amount, c.cost_date, c.description, c.external_id,
                    c.operation_type,
                    cat.id AS category_id, cat.code AS category_code, l.marketplace_sku
             FROM marketplace_costs c
             JOIN marketplace_cost_categories cat ON c.category_id = cat.id
             LEFT JOIN marketplace_listings l ON c.listing_id = l.id
             WHERE c.company_id = :companyId
               AND c.listing_id = :listingId
               AND c.cost_date = :date',
            [
                'companyId' => $companyId,
                'listingId' => $listingId,
                'date' => $date->format('Y-m-d'),
            ],
        );

        // operationType — source of truth для классификации charge vs storno.
        // После Phase 2B колонка гарантированно NOT NULL для всех строк.
        return array_map(static fn (array $row): CostData => new CostData(
            marketplace: MarketplaceType::from($row['marketplace']),
            categoryCode: $row['category_code'],
            amount: $row['amount'],
            costDate: new \DateTimeImmutable($row['cost_date']),
            categoryId: $row['category_id'],
            marketplaceSku: $row['marketplace_sku'] ?? null,
            description: $row['description'],
            externalId: $row['external_id'],
            operationType: $row['operation_type'],
        ), $rows);
    }

    /**
     * @return ActiveListingDTO[]
     */
    public function getActiveListings(string $companyId, ?string $marketplace): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('l.id', 'l.marketplace', 'l.marketplace_sku AS marketplace_sku', 'l.name')
            ->from('marketplace_listings', 'l')
            ->where('l.company_id = :companyId')
            ->andWhere('l.is_active = :active')
            ->setParameter('companyId', $companyId)
            ->setParameter('active', true);

        if (null !== $marketplace) {
            $qb->andWhere('l.marketplace = :marketplace')
                ->setParameter('marketplace', $marketplace);
        }

        $rows = $qb->executeQuery()->fetchAllAssociative();

        return array_map(static fn (array $row) => new ActiveListingDTO(
            id: $row['id'],
            marketplace: $row['marketplace'],
            marketplaceSku: $row['marketplace_sku'],
            name: $row['name'],
        ), $rows);
    }

    public function findListingById(string $companyId, string $listingId): ?ActiveListingDTO
    {
        $row = $this->connection->fetchAssociative(
            'SELECT l.id, l.marketplace, l.marketplace_sku AS marketplace_sku, l.name
             FROM marketplace_listings l
             WHERE l.id = :id AND l.company_id = :companyId',
            ['id' => $listingId, 'companyId' => $companyId],
        );

        if (false === $row) {
            return null;
        }

        return new ActiveListingDTO(
            id: $row['id'],
            marketplace: $row['marketplace'],
            marketplaceSku: $row['marketplace_sku'],
            name: $row['name'],
        );
    }

    public function getCostPriceForListing(
        string $companyId,
        string $listingId,
        \DateTimeImmutable $date,
    ): ?string {
        $result = $this->costPriceResolver->resolve($companyId, $listingId, $date);

        return 0 === bccomp($result, '0.00', 2) ? null : $result;
    }

    /**
     * Себестоимость набора листингов на дату одним запросом, по правилам
     * getCostPriceForListing(): листинг без записей или с нулевой ценой в результат
     * не попадает.
     *
     * @param list<string> $listingIds
     *
     * @return array<string, string> listingId => decimal-string
     */
    public function getCostPricesForListingsOnDate(
        string $companyId,
        array $listingIds,
        \DateTimeImmutable $date,
    ): array {
        $prices = $this->costPriceByListingsOnDateQuery->execute($companyId, $listingIds, $date);

        return array_filter(
            $prices,
            static fn (string $price): bool => 0 !== bccomp($price, '0.00', 2),
        );
    }

    /**
     * @return array<array{id: string, code: string, name: string}>
     */
    public function getCostCategoriesForCompany(
        string $companyId,
        string $marketplace,
    ): array {
        return $this->costCategoriesQuery->fetchForCompanyAndMarketplace($companyId, $marketplace);
    }

    /**
     * Находит все листинги (включая неактивные) по marketplace SKU (родительский артикул / nm_id в WB).
     * Без фильтра is_active — нужен при обработке исторических отчётов, когда листинг мог быть
     * деактивирован после даты отчёта.
     *
     * @return list<array{id: string, parentSku: string}>
     */
    public function findListingsByMarketplaceSku(
        string $companyId,
        string $marketplace,
        string $marketplaceSku,
    ): array {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id, l.marketplace_sku AS parent_sku
             FROM marketplace_listings l
             WHERE l.company_id = :companyId
               AND l.marketplace = :marketplace
               AND l.marketplace_sku = :marketplaceSku',
            [
                'companyId' => $companyId,
                'marketplace' => $marketplace,
                'marketplaceSku' => $marketplaceSku,
            ],
        );

        return array_map(static fn (array $row) => [
            'id' => $row['id'],
            'parentSku' => $row['parent_sku'],
        ], $rows);
    }

    /**
     * Bulk-вариант {@see self::findListingsByMarketplaceSku()}: один запрос на набор SKU.
     * Результат сгруппирован по parentSku; SKU без листингов в ключах отсутствуют
     * (caller должен обработать их отдельно).
     *
     * @param string[] $marketplaceSkus
     *
     * @return array<string, list<array{id: string, parentSku: string, size: string}>> parentSku => listings (size — WB `techSize`, `UNKNOWN` без размера)
     */
    public function findListingsByMarketplaceSkus(
        string $companyId,
        string $marketplace,
        array $marketplaceSkus,
    ): array {
        if ([] === $marketplaceSkus) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id, l.marketplace_sku AS parent_sku, l.size
             FROM marketplace_listings l
             WHERE l.company_id = :companyId
               AND l.marketplace = :marketplace
               AND l.marketplace_sku IN (:marketplaceSkus)',
            [
                'companyId' => $companyId,
                'marketplace' => $marketplace,
                'marketplaceSkus' => array_values(array_unique($marketplaceSkus)),
            ],
            ['marketplaceSkus' => ArrayParameterType::STRING],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[$row['parent_sku']][] = [
                'id' => $row['id'],
                'parentSku' => $row['parent_sku'],
                'size' => (string) $row['size'],
            ];
        }

        return $result;
    }

    /**
     * Находит листинги по идентификатору варианта товара на маркетплейсе.
     * Для Wildberries marketplaceVariantId содержит chrtId размера.
     *
     * @param list<string> $marketplaceVariantIds
     *
     * @return array<string, array{id: string, parentSku: string, variantId: string, size: string}>
     */
    public function findListingsByMarketplaceVariantIds(
        string $companyId,
        string $marketplace,
        array $marketplaceVariantIds,
    ): array {
        if ([] === $marketplaceVariantIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id,
                    l.marketplace_sku AS parent_sku,
                    l.marketplace_variant_id AS variant_id,
                    l.size
             FROM marketplace_listings l
            WHERE l.company_id = :companyId
               AND l.marketplace = :marketplace
               AND l.marketplace_variant_id IN (:marketplaceVariantIds)',
            [
                'companyId' => $companyId,
                'marketplace' => $marketplace,
                'marketplaceVariantIds' => array_values(array_unique($marketplaceVariantIds)),
            ],
            ['marketplaceVariantIds' => ArrayParameterType::STRING],
        );

        $result = [];
        foreach ($rows as $row) {
            $variantId = (string) $row['variant_id'];
            $result[$variantId] = [
                'id' => (string) $row['id'],
                'parentSku' => (string) $row['parent_sku'],
                'variantId' => $variantId,
                'size' => (string) $row['size'],
            ];
        }

        return $result;
    }

    /**
     * Bulk-запрос продаж для набора листингов за одну дату.
     * Листинги без продаж в результате отсутствуют (caller должен подставить 0 самостоятельно).
     *
     * @param string[] $listingIds
     *
     * @return array<string, int> listingId => суммарное количество продаж
     */
    public function getSalesQuantitiesForListings(
        string $companyId,
        array $listingIds,
        \DateTimeImmutable $date,
    ): array {
        if ([] === $listingIds) {
            return [];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.listing_id, SUM(s.quantity) AS total_quantity
             FROM marketplace_sales s
             WHERE s.company_id = :companyId
               AND s.listing_id IN (:listingIds)
               AND s.sale_date = :date
             GROUP BY s.listing_id',
            [
                'companyId' => $companyId,
                'listingIds' => $listingIds,
                'date' => $date->format('Y-m-d'),
            ],
            ['listingIds' => ArrayParameterType::STRING],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[$row['listing_id']] = (int) $row['total_quantity'];
        }

        return $result;
    }

    /**
     * @return array<string, \App\Marketplace\DTO\ListingSalesAggregateDTO> keyed by listingId
     */
    public function getSalesAggregatesByListing(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        return $this->salesAggregateQuery->executeByPeriod($companyId, $marketplace, $from, $to);
    }

    /**
     * @return array<string, \App\Marketplace\DTO\ListingReturnAggregateDTO> keyed by listingId
     */
    public function getReturnAggregatesByListing(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        return $this->returnAggregateQuery->executeByPeriod($companyId, $marketplace, $from, $to);
    }

    /**
     * Выручка по цене с СПП (продажи − возвраты) и НДС с неё.
     *
     * @param array<string, int> $vatRates Y-m => ставка НДС, % (`VatRatesByMonth`)
     * @param list<string> $detailListingIds листинги, для которых нужны известные цены по дням
     *
     * @return array<string, \App\Marketplace\DTO\ListingRevenueWithSppDTO> keyed by listingId
     */
    public function getRevenueWithSppByListing(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array $vatRates,
        array $detailListingIds = [],
    ): array {
        return $this->revenueWithSppQuery->executeByPeriod($companyId, $marketplace, $from, $to, $vatRates, $detailListingIds);
    }

    /**
     * @return array<string, list<\App\Marketplace\DTO\ListingCostCategoryAggregateDTO>> keyed by listingId
     */
    public function getCostAggregatesByListing(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        return $this->costAggregateQuery->executeByPeriod($companyId, $marketplace, $from, $to);
    }

    /**
     * Доля партнёров в обработке отправлений Ozon. В каноне оба вида Drop-off объединены.
     *
     * @param list<string> $listingIds
     *
     * @return array<string, array<string, int>> листинг => день => расход на партнёров в копейках
     */
    public function ozonPartnerDropoffByDay(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, array $listingIds): array
    {
        return $this->costAggregateQuery->ozonPartnerDropoffByDay($companyId, $from, $to, $listingIds);
    }

    /**
     * Затраты без привязки к листингу по категориям за период — строка «Не распределено
     * по товарам» в отчётах по листингам. Рекламные категории под статистикой исключены.
     *
     * @return list<\App\Marketplace\DTO\UnallocatedCostCategoryAggregateDTO>
     */
    public function getUnallocatedCostAggregates(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
    ): array {
        return $this->costAggregateQuery->executeUnallocatedByPeriod($companyId, $marketplace, $from, $to);
    }

    /**
     * @param list<string> $listingIds
     *
     * @return array<string, \App\Marketplace\DTO\ListingMetaDTO> keyed by id
     */
    public function getListingsMetaByIds(
        string $companyId,
        array $listingIds,
    ): array {
        return $this->listingMetaQuery->findByIds($companyId, $listingIds);
    }

    public function getExternalMappingSourceVersion(string $companyId, string $marketplace): \App\Marketplace\DTO\ExternalMappingSourceVersion
    {
        Assert::uuid($companyId);
        Assert::inArray($marketplace, ['ozon', 'wildberries']);
        $row = $this->connection->fetchAssociative(<<<'SQL'
            SELECT COUNT(*) AS total, md5(COALESCE(string_agg(md5(jsonb_build_array(l.id, l.marketplace_sku, l.supplier_sku,
                l.name, l.size, l.is_active, l.marketplace_variant_id,
                (SELECT jsonb_agg(b.barcode ORDER BY b.barcode COLLATE "C") FROM marketplace_listing_barcodes b
                    WHERE b.company_id=l.company_id AND b.listing_id=l.id AND b.marketplace=l.marketplace))::text), '' ORDER BY l.id), '')) AS fingerprint
            FROM marketplace_listings l WHERE l.company_id=:company AND l.marketplace=:marketplace
            SQL, ['company' => $companyId, 'marketplace' => $marketplace]);

        Assert::isArray($row);

        return new \App\Marketplace\DTO\ExternalMappingSourceVersion((string) $row['fingerprint'], (int) $row['total']);
    }

    /** @return list<\App\Marketplace\DTO\ListingMetaDTO> Keyset scan; ID order is stable under concurrent inserts. */
    public function getListingsAfterForExternalMapping(string $companyId, string $marketplace, ?string $afterId, int $limit = 100): array
    {
        Assert::uuid($companyId);
        Assert::inArray($marketplace, ['ozon', 'wildberries']);
        Assert::range($limit, 1, 100);
        if (null !== $afterId) {
            Assert::uuid($afterId);
        }
        $ids = $this->connection->fetchFirstColumn('SELECT id FROM marketplace_listings WHERE company_id=:company AND marketplace=:marketplace
            AND (CAST(:after AS UUID) IS NULL OR id>CAST(:after AS UUID)) ORDER BY id LIMIT '.$limit,
            ['company' => $companyId, 'marketplace' => $marketplace, 'after' => $afterId]);
        $metadata = $this->listingMetaQuery->findByIds($companyId, $ids);
        $items = [];
        foreach ($ids as $id) {
            if (isset($metadata[$id])) {
                $items[] = $metadata[$id];
            }
        }

        return $items;
    }

    /** Holds listing FOR UPDATE and existing barcodes FOR SHARE until caller commit; prevents barcode inserts, transfers and deletes. Returns fresh DBAL metadata. */
    public function lockListingMetaForExternalMapping(string $companyId, string $listingId): ?\App\Marketplace\DTO\ListingMetaDTO
    {
        return $this->listingMetaQuery->lockForExternalMapping($companyId, $listingId);
    }

    public function paginateListingsForExternalMapping(
        string $companyId,
        ?string $marketplace,
        ?string $search,
        int $page = 1,
        int $perPage = 25,
    ): ListingMetaPageDTO {
        Assert::uuid($companyId);
        Assert::greaterThanEq($page, 1);
        Assert::range($perPage, 1, 100);
        $type = null === $marketplace ? null : MarketplaceType::tryFrom($marketplace);
        Assert::true(null === $marketplace || null !== $type, 'Unknown marketplace.');
        $search = null === $search ? null : trim($search);
        $search = '' === $search ? null : $search;
        Assert::lessThanEq(mb_strlen($search ?? ''), 100);
        $pager = $this->listingsQuery->paginate($companyId, new ListingsFilter(marketplace: $type, search: $search), 1, $perPage);
        $total = $pager->getNbResults();
        if ($page > max(1, $pager->getNbPages())) {
            return new ListingMetaPageDTO([], $page, $perPage, $total);
        }
        $pager->setCurrentPage($page);
        $ids = [];
        foreach ($pager->getCurrentPageResults() as $listing) {
            $ids[] = $listing->getId();
        }
        $metadata = $this->listingMetaQuery->findByIds($companyId, $ids);
        $items = [];
        foreach ($ids as $id) {
            if (isset($metadata[$id])) {
                $items[] = $metadata[$id];
            }
        }

        return new ListingMetaPageDTO($items, $page, $perPage, $total);
    }

    /**
     * Пакетно резолвит listingId в productId для заданной компании.
     *
     * Возвращает ассоциативный массив [listingId => productId|null]:
     * - listingId присутствует в результате только если найден и принадлежит указанной компании (IDOR-защита)
     * - productId = null если листинг существует, но не привязан к продукту (orphan)
     * - listingId, который не существует или принадлежит другой компании — отсутствует в результирующем массиве
     *
     * Используется при парсинге raw snapshot'ов остатков в нормализованные StockSnapshot записи.
     *
     * @param string $companyId UUID компании
     * @param array<string> $listingIds массив UUID листингов (max 5000)
     *
     * @return array<string, string|null> map listingId → productId|null
     */
    public function resolveListingsToProducts(string $companyId, array $listingIds): array
    {
        Assert::uuid($companyId);
        Assert::maxCount($listingIds, 5000);

        if ([] === $listingIds) {
            return [];
        }

        Assert::allUuid($listingIds);

        return $this->listingRepository->findListingToProductMap($companyId, $listingIds);
    }

    /**
     * Листинги других площадок компании с теми же штрихкодами (точное совпадение строки).
     *
     * @param list<string> $barcodes
     *
     * @return array<string,list<string>> barcode => listing IDs, только площадки кроме $excludeMarketplace
     */
    public function getListingIdsByBarcodes(string $companyId, array $barcodes, string $excludeMarketplace): array
    {
        Assert::uuid($companyId);
        Assert::maxCount($barcodes, 5000);
        if ([] === $barcodes) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT b.barcode, b.listing_id FROM marketplace_listing_barcodes b
             WHERE b.company_id=:company AND b.marketplace<>:marketplace AND b.barcode IN (:barcodes) ORDER BY b.barcode COLLATE "C", b.listing_id',
            ['company' => $companyId, 'marketplace' => $excludeMarketplace, 'barcodes' => array_values(array_unique($barcodes))], ['barcodes' => ArrayParameterType::STRING],
        );
        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['barcode']][] = (string) $row['listing_id'];
        }

        return $result;
    }

    /** @param list<string> $listingIds
     * @return array<string,list<string>> listingId => all exact barcode strings; missing/foreign IDs omitted
     */
    public function getListingBarcodesByIds(string $companyId, array $listingIds): array
    {
        Assert::uuid($companyId);
        Assert::maxCount($listingIds, 100);
        Assert::allUuid($listingIds);
        if ([] === $listingIds) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id, b.barcode FROM marketplace_listings l
             LEFT JOIN marketplace_listing_barcodes b ON b.listing_id=l.id AND b.company_id=l.company_id AND b.marketplace=l.marketplace
             WHERE l.company_id=:company AND l.id IN (:ids) ORDER BY l.id, b.barcode COLLATE "C"',
            ['company' => $companyId, 'ids' => $listingIds], ['ids' => ArrayParameterType::STRING],
        );
        $result = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            $result[$id] ??= [];
            if (null !== $row['barcode']) {
                $result[$id][] = (string) $row['barcode'];
            }
        }

        return $result;
    }

    /**
     * Баркоды листингов компании по маркетплейсу, ключ — баркод.
     * Inventory запрашивает по ним остатки склада продавца WB и маппит ответ на листинг.
     *
     * @return array<string, array{listingId: string, marketplaceSku: string, marketplaceVariantId: ?string}>
     */
    public function getListingBarcodes(string $companyId, string $marketplace): array
    {
        Assert::uuid($companyId);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT b.barcode, l.id, l.marketplace_sku, l.marketplace_variant_id
             FROM marketplace_listing_barcodes b
             JOIN marketplace_listings l ON l.id = b.listing_id
            WHERE b.company_id = :companyId
              AND l.marketplace = :marketplace',
            ['companyId' => $companyId, 'marketplace' => $marketplace],
        );

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row['barcode']] = [
                'listingId' => (string) $row['id'],
                'marketplaceSku' => (string) $row['marketplace_sku'],
                'marketplaceVariantId' => null !== $row['marketplace_variant_id'] ? (string) $row['marketplace_variant_id'] : null,
            ];
        }

        return $result;
    }

    public function refreshWbListingCatalog(string $companyId, string $connectionId): int
    {
        Assert::uuid($companyId);
        Assert::uuid($connectionId);

        return ($this->refreshWbListingCatalogAction)($companyId, $connectionId);
    }
}
