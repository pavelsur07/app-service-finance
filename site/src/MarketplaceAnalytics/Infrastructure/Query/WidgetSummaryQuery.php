<?php

declare(strict_types=1);

namespace App\MarketplaceAnalytics\Infrastructure\Query;

use App\Company\Facade\VatRatesByMonth;
use App\Marketplace\Domain\PlPreview\AdStatisticsCostCategories;
use App\Marketplace\Enum\AdSpendKind;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceAds\Facade\MarketplaceAdsFacade;
use App\MarketplaceAnalytics\Application\Service\MarketplaceCostAnalyticsGroupResolver;
use App\MarketplaceAnalytics\Application\Service\OzonOrderAdCoverage;
use App\MarketplaceEconomics\Facade\MarketplaceEconomicsFacadeInterface;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Сводка для карточек «Unit — Экономика» за период — та же арифметика, что «Итого»
 * таблицы (UnitExtendedQuery): на экране одна прибыль (решение Владельца 09.11.2026).
 *
 * Все суммы возвращаются в P&L-конвенции (как в Ozon ЛК):
 *   доходы > 0, расходы < 0, profit = revenue + returnsTotal + vat + costPriceTotal + totalCosts.
 *
 * Затраты берутся напрямую из marketplace_costs БЕЗ фильтра listing_id IS NOT NULL —
 * это товары плюс строка «Не распределено по товарам» таблицы — и раскладываются по
 * колонкам таблицы (resolveUnitBucket). Реклама — статистика MarketplaceAds и оплата
 * за заказ Ozon, которой в статистике нет. Начисления рекламных категорий также
 * отдаются справкой adAccrued.
 *
 * Исключение — фильтр по тегам: тег живёт на листинге, поэтому под фильтром
 * считаются только затраты отфильтрованных листингов, а строки с
 * listing_id IS NULL выпадают — распределить их на конкретный тег не на чем.
 */
final readonly class WidgetSummaryQuery
{
    /** @var array<string, string> unit bucket → группа карточек */
    private const WIDGET_GROUPS = [
        'commission' => 'Комиссия',
        'logistics' => 'Логистика',
        'ads' => 'Реклама',
        'other' => 'Прочие',
    ];

    public function __construct(
        private MarketplaceFacade $marketplaceFacade,
        private MarketplaceAdsFacade $adsFacade,
        private Connection $connection,
        private MarketplaceCostAnalyticsGroupResolver $groupResolver,
        private OzonOrderAdAccrualQuery $orderAdAccruals,
        private OzonOrderAdCoverage $orderAdCoverage,
        private VatRatesByMonth $vatRates,
        private MarketplaceEconomicsFacadeInterface $economics,
    ) {
    }

    /**
     * @param list<string>|null $listingIds ограничение выборки листингами; null = без
     *                                      ограничения. Теги в листинги резолвит
     *                                      вызывающий — запрос остаётся агрегацией
     *                                      над явно заданным набором и не ходит
     *                                      в чужой модуль посреди подсчёта.
     *
     * @return array{
     *     buyoutQty?: int, buyoutShare?: float|null, buyoutRevenue?: float, buyoutPayment?: float, buyoutCostPrice?: float, buyoutCommission?: float, buyoutLogistics?: float, buyoutAcquiring?: float, buyoutVat?: float, buyoutFee?: float, buyoutLoss?: float, buyoutExpense?: float, buyoutGoodsReturn?: float, buyoutUnit?: float|null, promotion?: float, promotionDrr?: float|null,
     *     revenue: float,
     *     returnsTotal: float,
     *     vat: float,
     *     vatPayer: bool,
     *     vatMissingRows: int,
     *     costPriceTotal: float,
     *     totalCosts: float,
     *     profit: float,
     *     marginPercent: float|null,
     *     adAccrued: float|null,
     *     orderAds: array{linked: float, estimated: float, unlinked: float, lastAccrualDate: string|null, accruals: list<array{campaignId: string|null, date: string, amount: float}>}|null,
     *     widgetGroups: list<array<string, mixed>>,
     * }
     */
    public function getSummary(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $dateFrom,
        \DateTimeImmutable $dateTo,
        ?array $listingIds = null,
        bool $withOrderAds = false,
        bool $selfBuyouts = false,
    ): array {
        $sales = $this->marketplaceFacade->getSalesAggregatesByListing($companyId, $marketplace, $dateFrom, $dateTo);
        $returns = $this->marketplaceFacade->getReturnAggregatesByListing($companyId, $marketplace, $dateFrom, $dateTo);

        // Без НДС дневные цены нужны только для переноса самовыкупов.
        $vatRates = array_filter($this->vatRates->rates($companyId, $dateFrom, $dateTo));
        $moves = $selfBuyouts ? $this->economics->directSelfBuyouts($companyId, $dateFrom, $dateTo, $marketplace, $vatRates) : [];
        $revenueWithSpp = [] === $vatRates && [] === $moves
            ? []
            : $this->marketplaceFacade->getRevenueWithSppByListing($companyId, $marketplace, $dateFrom, $dateTo, $vatRates, array_keys($moves));

        // Под фильтром по тегам виджеты обязаны считать то же, что строка «Итого»
        // таблицы на этой же странице. Иначе карточка сверху утверждает одно,
        // а итог под ней — другое, и обе цифры перестают что-либо значить.
        if (null !== $listingIds) {
            $allowedKeys = array_flip($listingIds);
            $sales = array_intersect_key($sales, $allowedKeys);
            $returns = array_intersect_key($returns, $allowedKeys);
            $revenueWithSpp = array_intersect_key($revenueWithSpp, $allowedKeys);
        }

        $costRows = $this->getCostAggregates($companyId, $marketplace, $dateFrom, $dateTo, $listingIds);

        $revenue = 0.0;
        $returnsTotal = 0.0;
        $vat = 0.0;
        $vatMissingRows = 0;
        $costPriceTotal = 0.0;

        $groups = [];
        foreach (self::WIDGET_GROUPS as $groupName) {
            $groups[$groupName] = [
                'serviceGroup' => $groupName,
                'costsAmount' => 0.0,
                'stornoAmount' => 0.0,
                'netAmount' => 0.0,
                'categories' => [],
            ];
        }

        foreach ($sales as $sale) {
            $revenue += (float) $sale->revenue;
            $costPriceTotal -= (float) $sale->costPriceTotal;
        }

        foreach ($returns as $ret) {
            $returnsTotal -= (float) $ret->returnsTotal;
            $costPriceTotal += (float) $ret->costPriceTotal;
        }

        foreach ($revenueWithSpp as $row) {
            $vat -= (float) $row->vat;
            $vatMissingRows += $row->missingVatRows;
        }

        // Costs — плоский список категорий (без листингов).
        // Включает категории с listing_id = NULL (CPC, хранение и т.п.).
        $adCodes = AdStatisticsCostCategories::codes();
        $adAccrued = 0.0;
        $payPerOrderStatistics = null;
        $coveredByListing = 0.0;
        foreach ($costRows as $row) {
            if ($row['has_listing'] && MarketplaceCostAnalyticsGroupResolver::isOzonOrderAdCost($row['marketplace'], $row['category_code'])) {
                $listingCosts = $this->marketplaceFacade->getCostAggregatesByListing($companyId, MarketplaceType::OZON->value, $dateFrom, $dateTo);
                if (null !== $listingIds) {
                    $listingCosts = array_intersect_key($listingCosts, array_flip($listingIds));
                }
                $coveredByListing = array_sum($this->orderAdCoverage->byListing($companyId, $dateFrom, $dateTo, $listingCosts));
                break;
            }
        }
        $remainingLinkedCoverage = $coveredByListing;
        $usedCoverage = $coveredByListing;
        $orderAdNet = 0.0;
        $orderAdUnlinkedNet = 0.0;
        foreach ($costRows as $row) {
            $code = (string) $row['category_code'];
            $name = (string) $row['category_name'];
            $costsAmt = (float) $row['costs_amount'];
            $stornoAmt = (float) $row['storno_amount'];
            $netAmt = (float) $row['net_amount'];

            // Расход на рекламу уже в статистике (группа «Реклама» ниже): учётная сумма
            // посчитала бы его второй раз. Она — только справка под карточкой.
            if (in_array($code, $adCodes, true)) {
                $adAccrued += $netAmt;

                continue;
            }

            $marketplaceFromRow = (string) $row['marketplace'];
            if (MarketplaceCostAnalyticsGroupResolver::isOzonOrderAdCost($marketplaceFromRow, $code)) {
                $adAccrued += $netAmt;
                $unlinkedNet = (float) $row['unlinked_net_amount'];
                $coveredUnlinked = 0.0;
                if (null === $listingIds && $unlinkedNet < 0.0) {
                    $payPerOrderStatistics ??= (float) $this->adsFacade->getTotalAdCostForPeriod($companyId, $dateFrom, $dateTo, MarketplaceType::OZON->value, AdSpendKind::PAY_PER_ORDER);
                    $coveredUnlinked = $this->orderAdCoverage->withoutListing(-$unlinkedNet, $payPerOrderStatistics, $usedCoverage);
                    $usedCoverage += $coveredUnlinked;
                }
                $coveredLinked = min($remainingLinkedCoverage, -(float) $row['linked_costs_amount']);
                $remainingLinkedCoverage -= $coveredLinked;
                $covered = $coveredUnlinked + $coveredLinked;
                $costsAmt += $covered;
                $netAmt += $covered;
                $orderAdNet += $netAmt;
                $orderAdUnlinkedNet += $unlinkedNet + $coveredUnlinked;
                $name = MarketplaceCostAnalyticsGroupResolver::OZON_ORDER_AD_COST_NAME;
            }
            $bucket = $this->groupResolver->resolveUnitBucket($marketplaceFromRow, $code, $name);
            $group = self::WIDGET_GROUPS[$bucket] ?? self::WIDGET_GROUPS['other'];

            $groups[$group]['costsAmount'] += $costsAmt;
            $groups[$group]['stornoAmount'] += $stornoAmt;
            $groups[$group]['netAmount'] += $netAmt;

            // Агрегируем одинаковые categoryCode внутри группы
            // (на всякий случай — SQL уже группирует по cc.code, cc.name)
            $categoryKey = $marketplaceFromRow.':'.$code;

            if (!isset($groups[$group]['categories'][$categoryKey])) {
                $groups[$group]['categories'][$categoryKey] = [
                    'code' => $code,
                    'name' => $name,
                    'costsAmount' => 0.0,
                    'stornoAmount' => 0.0,
                    'netAmount' => 0.0,
                ];
            }

            $groups[$group]['categories'][$categoryKey]['costsAmount'] += $costsAmt;
            $groups[$group]['categories'][$categoryKey]['stornoAmount'] += $stornoAmt;
            $groups[$group]['categories'][$categoryKey]['netAmount'] += $netAmt;
        }

        // Реклама — как totals.adSpend таблицы: без тегов вся за период (с неатрибутированной),
        // под тегами — атрибутированная по листингам набора.
        $adSpend = null === $listingIds
            ? (float) $this->adsFacade->getTotalAdCostForPeriod($companyId, $dateFrom, $dateTo, $marketplace)
            : array_sum(array_map(
                'floatval',
                array_intersect_key(
                    $this->adsFacade->getAdSpendByListingForPeriod($companyId, $dateFrom, $dateTo, $marketplace),
                    array_flip($listingIds),
                ),
            ));
        $groups[self::WIDGET_GROUPS['ads']]['costsAmount'] -= $adSpend;
        $groups[self::WIDGET_GROUPS['ads']]['netAmount'] -= $adSpend;

        $orderAds = null;
        if ($withOrderAds && (null === $marketplace || MarketplaceType::OZON->value === $marketplace)) {
            $attribution = $this->adsFacade->getOzonPayPerOrderAttribution($companyId, $dateFrom, $dateTo, $listingIds);
            $payPerOrderStatistics ??= null === $listingIds
                ? (float) $this->adsFacade->getTotalAdCostForPeriod($companyId, $dateFrom, $dateTo, MarketplaceType::OZON->value, AdSpendKind::PAY_PER_ORDER)
                : $attribution['linked'];
            $accruals = $this->orderAdAccruals->byCampaignAndDay($companyId, $dateFrom, $dateTo, $listingIds);
            if ([] !== $accruals || 0.0 !== $payPerOrderStatistics) {
                $orderAds = [
                    'linked' => round($attribution['linked'] - ($orderAdNet - $orderAdUnlinkedNet), 2),
                    'estimated' => round($attribution['estimated'], 2),
                    'unlinked' => round($payPerOrderStatistics - $attribution['linked'] - $orderAdUnlinkedNet, 2),
                    'lastAccrualDate' => $accruals[0]['date'] ?? null,
                    'accruals' => $accruals,
                ];
            }
        }

        $extra = [];
        if ($selfBuyouts) {
            $buyout = new UnitBuyouts();
            $moves = array_intersect_key($moves, $sales);
            $partners = [] !== $moves && (null === $marketplace || MarketplaceType::OZON->value === $marketplace)
                ? $this->marketplaceFacade->ozonPartnerDropoffByDay($companyId, $dateFrom, $dateTo, array_keys($moves)) : [];
            foreach ($moves as $id => $move) {
                $buyout->add($move, $sales[$id], $revenueWithSpp[$id] ?? null, $partners[$id] ?? []);
            }
            $revenue = round($revenue - $buyout->revenue / 100, 2);
            $vat += $buyout->vat / 100;
            $costPriceTotal += $buyout->costPrice / 100;
            $extra = $buyout->columns(array_sum(array_column($sales, 'quantity')) - $buyout->quantity, $revenue, $adSpend - $orderAdNet);
            foreach ($buyout->costChanges() as $bucket => $change) {
                $name = self::WIDGET_GROUPS[$bucket] ?? 'Самовыкупы';
                $groups[$name] ??= ['serviceGroup' => $name, 'costsAmount' => 0.0, 'stornoAmount' => 0.0, 'netAmount' => 0.0, 'categories' => []];
                $groups[$name]['netAmount'] -= $change;
                $groups[$name]['costsAmount'] -= max(0, $change);
                $groups[$name]['stornoAmount'] += max(0, -$change);
                $groups[$name]['categories'][] = [
                    'code' => 'self_buyout_'.$bucket, 'name' => 'Самовыкупы',
                    'costsAmount' => -max(0, $change), 'stornoAmount' => max(0, -$change), 'netAmount' => -$change,
                ];
            }
        }

        // Build widgetGroups list with rounding and sorting
        $widgetGroups = [];
        $totalCosts = 0.0;
        foreach ($groups as $group) {
            $categories = [];
            foreach ($group['categories'] as $cat) {
                $categories[] = [
                    'code' => $cat['code'],
                    'name' => $cat['name'],
                    'costsAmount' => round($cat['costsAmount'], 2),
                    'stornoAmount' => round($cat['stornoAmount'], 2),
                    'netAmount' => round($cat['netAmount'], 2),
                ];
            }

            usort($categories, static fn (array $a, array $b): int => $a['netAmount'] <=> $b['netAmount']);

            $netAmount = round($group['netAmount'], 2);
            $totalCosts += $netAmount;

            $widgetGroups[] = [
                'serviceGroup' => $group['serviceGroup'],
                'costsAmount' => round($group['costsAmount'], 2),
                'stornoAmount' => round($group['stornoAmount'], 2),
                'netAmount' => $netAmount,
                'categories' => $categories,
            ];
        }

        usort($widgetGroups, static fn (array $a, array $b): int => $a['netAmount'] <=> $b['netAmount']);

        $totalCosts = round($totalCosts, 2);
        $revenue = round($revenue, 2);
        $returnsTotal = round($returnsTotal, 2);
        $costPriceTotal = round($costPriceTotal, 2);
        $vat = round($vat, 2);
        $profit = round($revenue + $returnsTotal + $vat + $costPriceTotal + $totalCosts, 2);

        $marginPercent = $revenue > 0 ? round($profit / $revenue * 100, 1) : null;

        return [
            ...$extra,
            'revenue' => $revenue,
            'returnsTotal' => $returnsTotal,
            'vat' => $vat,
            'vatPayer' => [] !== $vatRates,
            'vatMissingRows' => $vatMissingRows,
            'costPriceTotal' => $costPriceTotal,
            'totalCosts' => $totalCosts,
            'profit' => $profit,
            'marginPercent' => $marginPercent,
            // Под тегами учётную рекламу не к чему относить — она лежит на кабинете.
            'adAccrued' => null === $listingIds ? round($adAccrued, 2) : null,
            'orderAds' => $orderAds,
            'widgetGroups' => $widgetGroups,
        ];
    }

    /**
     * Затраты по всем категориям за период — БЕЗ фильтра по listing_id.
     * Суммы в P&L-конвенции: расходы < 0, сторно > 0.
     *
     * В отличие от ListingCostAggregateQuery (per-listing) сюда попадают
     * категории затрат с listing_id = NULL (CPC, хранение, кросс-докинг и т.п.).
     *
     * Знак берётся из operation_type — как у всех остальных строк.
     *
     * Раньше здесь стоял обход: ozon_compensation принудительно считался
     * доходом, ozon_decompensation расходом, независимо от operation_type. Он
     * закрывал дыру в исторических данных, где бэкфилл сохранил положительные
     * компенсации как charge. Дыры больше нет: на 11.09.2026 все 66 компенсаций
     * имеют storno, все 51 декомпенсация — charge, и ни одной строки, где обход
     * менял бы исход. При этом он маскировал бы настоящее направление у новых
     * данных: разбор by-day пишет знак по каждой записи.
     *
     * @param list<string>|null $listingIds null = без ограничения по листингам (прежнее
     *                                      поведение). Непустой список приходит только
     *                                      из фильтра по тегам и отсекает в том числе
     *                                      строки с listing_id IS NULL: CPC, хранение и
     *                                      прочие затраты, которые к конкретному тегу
     *                                      не относятся и распределить их не на чем.
     *                                      То же решение принято для totals.adSpend
     *                                      в UnitExtendedQuery.
     *
     * @return list<array{
     *     marketplace: string,
     *     category_code: string,
     *     category_name: string,
     *     net_amount: string,
     *     costs_amount: string,
     *     storno_amount: string,
     *     unlinked_net_amount: string,
     *     has_listing: bool,
     *     linked_costs_amount: string,
     * }>
     */
    private function getCostAggregates(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        ?array $listingIds = null,
    ): array {
        // Скоуп пуст (тег не выбрал ни одного листинга) — атрибутируемых затрат нет.
        // Возврат пустого списка здесь, а не `IN ()` в SQL, который Postgres не примет.
        if ([] === $listingIds) {
            return [];
        }

        $mpFilter = null !== $marketplace ? 'AND c.marketplace = :marketplace' : '';
        $listingFilter = null !== $listingIds ? 'AND c.listing_id IN (:listingIds)' : '';

        /** @var list<array{
         *     marketplace: string,
         *     category_code: string,
         *     category_name: string,
         *     net_amount: string,
         *     costs_amount: string,
         *     storno_amount: string,
         *     unlinked_net_amount: string,
         *     has_listing: bool,
         *     linked_costs_amount: string,
         * }> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            SELECT
                marketplace,
                category_code,
                category_name,
                SUM(CASE WHEN effective_op = 'storno' THEN  ABS(amount) ELSE -ABS(amount) END) AS net_amount,
                SUM(CASE WHEN effective_op = 'storno' THEN 0            ELSE -ABS(amount) END) AS costs_amount,
                SUM(CASE WHEN effective_op = 'storno' THEN  ABS(amount) ELSE 0             END) AS storno_amount,
                COALESCE(SUM(CASE WHEN effective_op = 'storno' THEN ABS(amount) ELSE -ABS(amount) END)
                    FILTER (WHERE listing_id IS NULL), 0) AS unlinked_net_amount,
                BOOL_OR(listing_id IS NOT NULL) AS has_listing,
                COALESCE(SUM(-ABS(amount)) FILTER (WHERE listing_id IS NOT NULL AND effective_op IS DISTINCT FROM 'storno'), 0) AS linked_costs_amount
            FROM (
                SELECT
                    c.marketplace AS marketplace,
                    cc.code  AS category_code,
                    cc.name  AS category_name,
                    c.amount AS amount,
                    c.listing_id,
                    c.operation_type AS effective_op
                FROM marketplace_costs c
                JOIN marketplace_cost_categories cc ON cc.id = c.category_id AND cc.company_id = c.company_id
                WHERE c.company_id = :companyId
                  AND c.cost_date >= :periodFrom
                  AND c.cost_date <= :periodTo
                  {$mpFilter}
                  {$listingFilter}
            ) AS normalized
            GROUP BY marketplace, category_code, category_name
            ORDER BY costs_amount ASC
            SQL,
            array_filter([
                'companyId' => $companyId,
                'periodFrom' => $from->format('Y-m-d'),
                'periodTo' => $to->format('Y-m-d'),
                'marketplace' => $marketplace,
                'listingIds' => $listingIds,
            ], static fn ($v) => null !== $v),
            null !== $listingIds ? ['listingIds' => ArrayParameterType::STRING] : [],
        );

        return $rows;
    }
}
