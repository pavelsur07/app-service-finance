<?php

declare(strict_types=1);

namespace App\MarketplaceAnalytics\Infrastructure\Query;

use App\Company\Facade\VatRatesByMonth;
use App\Inventory\Facade\InventoryFacade;
use App\Marketplace\DTO\ListingTagDTO;
use App\Marketplace\DTO\UnallocatedCostCategoryAggregateDTO;
use App\Marketplace\Enum\AdSpendKind;
use App\Marketplace\Enum\MarketplaceType;
use App\Marketplace\Facade\ListingTagFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceAds\Facade\MarketplaceAdsFacade;
use App\MarketplaceAnalytics\Application\Service\MarketplaceCostAnalyticsGroupResolver;
use App\MarketplaceAnalytics\Application\Service\OzonOrderAdCoverage;
use App\MarketplaceEconomics\Facade\MarketplaceEconomicsFacadeInterface;
use App\Shared\Domain\AbcClass;
use App\Shared\Domain\AbcClassificationPolicy;

final readonly class UnitExtendedQuery
{
    public function __construct(
        private MarketplaceFacade $marketplaceFacade,
        private MarketplaceAdsFacade $adsFacade,
        private InventoryFacade $inventoryFacade,
        private MarketplaceCostAnalyticsGroupResolver $groupResolver,
        private ListingTagFacade $listingTagFacade,
        private AbcClassificationPolicy $abcPolicy,
        private OzonOrderAdCoverage $orderAdCoverage,
        private VatRatesByMonth $vatRates,
        private MarketplaceEconomicsFacadeInterface $economics,
    ) {
    }

    /**
     * @param list<string> $tagIds фильтр по тегам листингов; пустой = без фильтра
     *
     * @return array{items: list<array<string, mixed>>, totals: array<string, mixed>, unallocated: array<string, mixed>|null, tagSummary: list<array<string, mixed>>, stock: array{snapshotDateBySource: array<string, string>, staleSources: array<string, string>}}
     */
    public function execute(
        string $companyId,
        ?string $marketplace,
        string $periodFrom,
        string $periodTo,
        int $limit = 500,
        ?string $search = null,
        array $tagIds = [],
        bool $tagsMatchAll = false,
        bool $withTagSummary = false,
        bool $selfBuyouts = false,
    ): array {
        $from = new \DateTimeImmutable($periodFrom);
        $to = new \DateTimeImmutable($periodTo);
        $normalizedSearch = $this->normalizeSearch($search);

        $sales = $this->marketplaceFacade->getSalesAggregatesByListing($companyId, $marketplace, $from, $to);
        $returns = $this->marketplaceFacade->getReturnAggregatesByListing($companyId, $marketplace, $from, $to);
        $costs = $this->marketplaceFacade->getCostAggregatesByListing($companyId, $marketplace, $from, $to);
        $rates = $this->vatRates->rates($companyId, $from, $to);
        $moves = $selfBuyouts ? $this->economics->directSelfBuyouts($companyId, $from, $to, $marketplace, $rates) : [];
        $partners = [] !== $moves && (null === $marketplace || MarketplaceType::OZON->value === $marketplace)
            ? $this->marketplaceFacade->ozonPartnerDropoffByDay($companyId, $from, $to, array_keys($moves)) : [];
        $buyoutTotal = new UnitBuyouts();
        $revenueWithSppByListing = $this->marketplaceFacade->getRevenueWithSppByListing(
            $companyId,
            $marketplace,
            $from,
            $to,
            $rates,
            array_keys($moves),
        );

        // Контракт фасада Inventory отдаёт происхождение данных (дата снапшота, протухшие
        // источники). Здесь пока используется только карта количеств — замена нуля на
        // явное «нет данных» идёт отдельным этапом.
        //
        // $marketplace передаётся обязательно: остатки хранятся по всем источникам
        // компании, и без фильтра в отчёт по Ozon попали бы листинги Wildberries.
        $stockOnDate = $this->inventoryFacade->getStockQtyByListingOnReportDate($companyId, $to, $marketplace);
        $stockQtyByListing = $stockOnDate->qtyByListingId;

        // Листинги с ненулевым остатком — самостоятельный источник строк (см. merge ниже).
        // Нулевой остаток сюда не входит: строка «остаток 0, движения нет» ничего не
        // сообщает, а позиция, которая обнулилась и продавалась в периоде, придёт из продаж.
        $stockedListingIds = array_keys(array_filter(
            $stockQtyByListing,
            static fn (float $qty): bool => $qty > 0.0,
        ));

        $adSpendByListing = $this->adsFacade->getAdSpendByListingForPeriod(
            $companyId,
            $from,
            $to,
            $marketplace,
        );

        // Merge all unique listing IDs from five sources so listings
        // with only returns, costs, ad spend or stock are not lost.
        //
        // Листинг только с рекламой — строка с убытком на её сумму: товар, на который
        // тратили без продаж, и есть то, что тянет прибыль вниз. Без строки его реклама
        // под фильтром тегов выпадала бы из «Итого», а в карточках оставалась.
        // Остатки — залежавшийся товар без движения, ради него остатки и загружаются.
        $allListingIds = array_unique(array_merge(
            array_keys($sales),
            array_keys($returns),
            array_keys($costs),
            array_map('strval', array_keys($adSpendByListing)),
            $stockedListingIds,
        ));

        // Фильтр по тегам сужает набор ДО цикла, поэтому totals считаются уже по
        // отфильтрованным листингам без отдельной логики агрегатов.
        $tagIds = array_values(array_unique($tagIds));
        $tagFilterActive = [] !== $tagIds;
        if ($tagFilterActive) {
            $taggedListingIds = $this->listingTagFacade->listingIdsByTags($companyId, $tagIds, $tagsMatchAll);
            $allListingIds = array_values(array_intersect($allListingIds, $taggedListingIds));
        }

        // Теги для колонки/экспорта — один batch-запрос на весь (отфильтрованный) набор.
        $tagsByListing = $this->listingTagFacade->tagsForListings($companyId, array_values($allListingIds));

        // Fetch metadata (title, sku, marketplace) for listings not present in sales
        $nonSalesIds = array_values(array_diff($allListingIds, array_keys($sales)));
        $listingMeta = $this->marketplaceFacade->getListingsMetaByIds($companyId, $nonSalesIds);
        // Статистика рекламы может ссылаться на листинг, которого у компании нет (висячий
        // listing_id): строки у него не будет, его расход остаётся только в totals.adSpend.
        $stockedSet = array_flip($stockedListingIds);
        $allListingIds = array_values(array_filter(
            $allListingIds,
            static fn (string $listingId): bool => isset($listingMeta[$listingId])
                || isset($sales[$listingId]) || isset($returns[$listingId]) || isset($costs[$listingId])
                || isset($stockedSet[$listingId]),
        ));

        // Остаток без проданных в периоде единиц с известной себестоимостью оценивается по
        // истории цен листинга на конец периода — иначе залежавшийся товар, ради которого
        // остатки и показываются, остаётся без денежной оценки. Один запрос на весь набор.
        $historyCostListingIds = array_values(array_filter(
            $allListingIds,
            static fn (string $listingId): bool => isset($stockQtyByListing[$listingId])
                && 0 === ($sales[$listingId]->costPriceQuantity ?? 0),
        ));
        $historyCostByListing = $this->marketplaceFacade->getCostPricesForListingsOnDate(
            $companyId,
            $historyCostListingIds,
            $to,
        );

        $coveredByListing = $this->orderAdCoverage->byListing(
            $companyId,
            $from,
            $to,
            array_intersect_key($costs, array_flip($allListingIds)),
        );

        $items = [];
        $summaryRows = [];
        // База ABC — все листинги набора (как totals), до поиска и лимита: иначе класс
        // менялся бы при вводе в поиск.
        $abcRevenueBase = [];
        $abcProfitBase = [];
        $totals = [
            'revenue' => 0.0,
            'quantity' => 0,
            'returnsTotal' => 0.0,
            'returnsQuantity' => 0,
            'revenueWithSpp' => null,
            'vat' => 0.0,
            'sppMissingRows' => 0,
            'vatMissingRows' => 0,
            'costPriceTotal' => 0.0,
            'commission' => 0.0,
            'adSpend' => 0.0,
            'logistics' => 0.0,
            'otherCosts' => 0.0,
            'totalCosts' => 0.0,
            'profit' => 0.0,
        ];
        $costPriceSoldTotal = $costPriceReturnsTotal = 0.0;

        foreach ($allListingIds as $listingId) {
            $sale = $sales[$listingId] ?? null;
            $ret = $returns[$listingId] ?? null;
            $listingCosts = $costs[$listingId] ?? [];
            $meta = $listingMeta[$listingId] ?? null;

            $revenue = null !== $sale ? (float) $sale->revenue : 0.0;
            $quantity = null !== $sale ? $sale->quantity : 0;
            $returnsTotal = null !== $ret ? (float) $ret->returnsTotal : 0.0;
            $returnsQuantity = null !== $ret ? $ret->returnsQuantity : 0;
            $buyout = new UnitBuyouts();
            if (isset($moves[$listingId], $sale)) {
                $buyout->add($moves[$listingId], $sale, $revenueWithSppByListing[$listingId] ?? null, $partners[$listingId] ?? []);
                $buyoutTotal->merge($buyout);
                $revenue = round($revenue - $buyout->revenue / 100, 2);
                $quantity -= $buyout->quantity;
            }
            $netSoldQty = $quantity - $returnsQuantity;
            $spp = $revenueWithSppByListing[$listingId] ?? null;
            $knownRevenueWithSpp = isset($spp->revenueWithSpp) ? (float) $spp->revenueWithSpp : null;
            if (null !== $knownRevenueWithSpp && 0 !== $buyout->buyerPrice) {
                $knownRevenueWithSpp = round($knownRevenueWithSpp - $buyout->buyerPrice / 100, 2);
            }
            // null = цены с СПП нет ни у одной операции листинга; без продаж и возвратов — 0.
            $revenueWithSpp = null === $spp ? 0.0 : $knownRevenueWithSpp;
            $vat = round((float) ($spp->vat ?? '0') - $buyout->vat / 100, 2);
            $sppMissingRows = $spp->missingRows ?? 0;
            $vatMissingRows = $spp->missingVatRows ?? 0;
            $salesCostPrice = null !== $sale ? (float) $sale->costPriceTotal : 0.0;
            // Из чего сложилась costPriceTotal: все продажи − возвраты покупателей − самовыкупы (buyoutCostPrice).
            $costPriceSold = round($salesCostPrice, 2);
            $costPriceReturns = null !== $ret ? round((float) $ret->costPriceTotal, 2) : 0.0;
            $costPriceQuantity = null !== $sale ? $sale->costPriceQuantity : 0;
            $stockBase = $costPriceQuantity > 0 ? round($salesCostPrice / $costPriceQuantity, 2) : null;
            $salesCostPrice = round($salesCostPrice - $buyout->costPrice / 100, 2);
            $costPriceQuantity -= $buyout->costQuantity;
            // Возвращённые единицы возвращают себестоимость, как в ОПиУ (sale − return_cost_price).
            $costPriceTotal = round($salesCostPrice - (null !== $ret ? (float) $ret->costPriceTotal : 0.0), 2);
            // null = себестоимость единицы неизвестна: нет ни одной проданной единицы с
            // известной себестоимостью, делить нечего. Продажи при этом могли быть —
            // costPriceQuantity считает не все продажи, а только те, где себестоимость
            // известна. Это не то же самое, что «себестоимость равна нулю»: второе
            // возможно при известной себестоимости и должно показываться нулём.
            $costPriceUnit = $costPriceQuantity > 0
                ? round($salesCostPrice / $costPriceQuantity, 2)
                : null;

            // Отсутствие листинга в карте означает «остаток неизвестен»: снапшота нет
            // или он отброшен как протухший. Ноль здесь был бы утверждением о факте.
            $stockQty = $stockQtyByListing[$listingId] ?? null;
            $stockUnitCost = $stockBase
                ?? (isset($historyCostByListing[$listingId]) ? (float) $historyCostByListing[$listingId] : null);
            $stockCapitalRub = null !== $stockQty && null !== $stockUnitCost
                ? round($stockQty * $stockUnitCost, 2)
                : null;

            // Listing metadata: prefer sales source, fallback to listings table
            $title = $sale?->title ?? $meta?->title ?? '';
            $sku = $sale?->sku ?? $meta?->sku ?? '';
            $mp = $sale?->marketplace ?? $meta?->marketplace ?? '';
            $sellerArticle = $sale?->supplierSku ?? $meta?->supplierSku ?? '';

            // Classify costs
            $commission = 0.0;
            $logistics = 0.0;
            $otherCosts = 0.0;
            $orderAdAccrued = 0.0;
            $remainingOrderAdCoverage = $coveredByListing[$listingId] ?? 0.0;
            $allCategoriesRaw = [];

            foreach ($listingCosts as $cat) {
                $code = $cat->categoryCode;
                $net = (float) $cat->netAmount;
                $costsAmt = (float) $cat->costsAmount;
                $stornoAmt = (float) $cat->stornoAmount;

                $costMarketplace = '' !== $mp ? $mp : $marketplace;
                $orderAdCost = MarketplaceCostAnalyticsGroupResolver::isOzonOrderAdCost($costMarketplace, $code);
                if ($orderAdCost && $remainingOrderAdCoverage > 0.0) {
                    $covered = min($remainingOrderAdCoverage, $costsAmt);
                    $remainingOrderAdCoverage -= $covered;
                    $net -= $covered;
                    $costsAmt -= $covered;
                }

                $allCategoriesRaw[] = [
                    'marketplace' => '' !== $costMarketplace ? $costMarketplace : null,
                    'code' => $code,
                    'name' => $orderAdCost ? MarketplaceCostAnalyticsGroupResolver::OZON_ORDER_AD_COST_NAME : $cat->categoryName,
                    'costsAmount' => round($costsAmt, 2),
                    'stornoAmount' => round($stornoAmt, 2),
                    'netAmount' => round($net, 2),
                ];

                $unitBucket = $this->groupResolver->resolveUnitBucket(
                    '' !== $costMarketplace ? $costMarketplace : null,
                    $code,
                    $cat->categoryName,
                );

                if ('commission' === $unitBucket) {
                    $commission += $net;
                } elseif ('logistics' === $unitBucket) {
                    $logistics += $net;
                } elseif ('ads' === $unitBucket) {
                    $orderAdAccrued += $net;
                } else {
                    $otherCosts += $net;
                }
            }

            $changes = $buyout->costChanges();
            $commission = round($commission + ($changes['commission'] ?? 0), 2);
            $logistics = round($logistics + ($changes['logistics'] ?? 0), 2);
            $otherCosts = round($otherCosts + ($changes['other'] ?? 0), 2);
            $adSpend = round((float) ($adSpendByListing[$listingId] ?? '0') + $orderAdAccrued, 2);
            $totalCostsVal = round($commission + $logistics + $otherCosts + $adSpend + $buyout->expense / 100, 2);
            $profit = round(
                $revenue - $returnsTotal - $vat - $costPriceTotal
                - $commission - $logistics - $otherCosts - $adSpend - $buyout->expense / 100,
                2,
            );
            $drrPercent = $revenue > 0 ? round($adSpend / $revenue * 100, 1) : null;

            // Build breakdown grouped by serviceGroup
            $otherBreakdown = $this->buildBreakdown($allCategoriesRaw, true);
            $allBreakdown = $this->buildBreakdown($allCategoriesRaw, false);

            unset($changes['buyout']);
            foreach ($changes as $bucket => $change) {
                $name = ['commission' => 'Комиссия', 'logistics' => 'Логистика', 'other' => 'Прочие услуги'][$bucket];
                $group = ['serviceGroup' => 'Самовыкупы · '.$name, 'costsAmount' => max(0, $change), 'stornoAmount' => max(0, -$change), 'netAmount' => $change, 'categories' => []];
                $group['categories'][] = [
                    'code' => 'self_buyout_'.$bucket, 'name' => 'Перенос в самовыкупы',
                    'costsAmount' => max(0, $change), 'stornoAmount' => max(0, -$change), 'netAmount' => $change,
                ];
                $allBreakdown[] = $group;
                if ('other' === $bucket) {
                    $otherBreakdown[] = $group;
                }
            }
            if ($buyout->quantity > 0) {
                $parts = array_map(static fn (array $part): array => [
                    'code' => 'self_buyout_'.$part['code'], 'name' => $part['name'],
                    'costsAmount' => max(0, $part['amount']) / 100.0, 'stornoAmount' => max(0, -$part['amount']) / 100.0, 'netAmount' => $part['amount'] / 100.0,
                ], $buyout->expenseParts());
                $allBreakdown[] = [
                    'serviceGroup' => 'Самовыкупы · Расходы',
                    'costsAmount' => round(array_sum(array_column($parts, 'costsAmount')), 2),
                    'stornoAmount' => round(array_sum(array_column($parts, 'stornoAmount')), 2),
                    'netAmount' => $buyout->expense / 100.0,
                    'categories' => $parts,
                ];
            }

            $abcRevenueBase[$listingId] = $revenue - $returnsTotal;
            $abcProfitBase[$listingId] = $profit;

            $row = [
                ...($selfBuyouts ? $buyout->columns($quantity, $revenue, $adSpend) : []),
                'listingId' => $listingId,
                'title' => $title,
                'sku' => $sku,
                'sellerArticle' => $sellerArticle,
                'marketplace' => $mp,
                'revenue' => round($revenue, 2),
                'quantity' => $quantity,
                'averageCheckRub' => $this->averagePerNetSoldQty($revenue - $returnsTotal, $netSoldQty),
                'returnsTotal' => round($returnsTotal, 2),
                'returnsQuantity' => $returnsQuantity,
                'revenueWithSpp' => $revenueWithSpp,
                'vat' => null === $revenueWithSpp && $vatMissingRows > 0 ? null : $vat,
                'sppMissingRows' => $sppMissingRows,
                'vatMissingRows' => $vatMissingRows,
                'costPriceTotal' => round($costPriceTotal, 2),
                'costPriceSold' => $costPriceSold,
                'costPriceReturns' => $costPriceReturns,
                'costPriceUnit' => $costPriceUnit,
                'stockQty' => $stockQty,
                'stockCapitalRub' => $stockCapitalRub,
                'commission' => $commission,
                'commissionAverageRub' => $this->averagePerNetSoldQty($commission, $netSoldQty),
                'adSpend' => $adSpend,
                'cacRub' => $this->averagePerNetSoldQty($adSpend, $netSoldQty),
                'drrPercent' => $drrPercent,
                'logistics' => $logistics,
                'otherCosts' => $otherCosts,
                'totalCosts' => $totalCostsVal,
                'profit' => $profit,
                'profitUnit' => $this->averagePerNetSoldQty($profit, $netSoldQty),
                'marginPercent' => $revenue > 0 ? round($profit / $revenue * 100, 1) : null,
                'roiPercent' => $costPriceTotal > 0 ? round($profit / $costPriceTotal * 100, 1) : null,
                'otherCostsBreakdown' => $otherBreakdown,
                'allCostsBreakdown' => $allBreakdown,
                'tags' => array_map(
                    static fn (ListingTagDTO $tag): array => $tag->toArray(),
                    $tagsByListing[$listingId] ?? [],
                ),
                'abcRevenue' => null,
                'abcProfit' => null,
            ];

            // Totals accumulate across ALL listings (not limited).
            // adSpend/totalCosts/profit will be recomputed below from getTotalAdCostForPeriod()
            // — sum of per-row adSpend may be < totals.adSpend by design (rows show only
            // attributed ad spend; totals include non-attributed for parity with
            // /marketplace-ads/efficiency).
            $totals['revenue'] += $revenue;
            $totals['quantity'] += $quantity;
            $totals['returnsTotal'] += $returnsTotal;
            $totals['returnsQuantity'] += $returnsQuantity;
            $totals['revenueWithSpp'] = $this->addKnown($totals['revenueWithSpp'], $knownRevenueWithSpp);
            $totals['vat'] += $vat;
            $totals['sppMissingRows'] += $sppMissingRows;
            $totals['vatMissingRows'] += $vatMissingRows;
            $totals['costPriceTotal'] += $costPriceTotal;
            $costPriceSoldTotal += $costPriceSold;
            $costPriceReturnsTotal += $costPriceReturns;
            $totals['commission'] += $commission;
            $totals['logistics'] += $logistics;
            $totals['otherCosts'] += $otherCosts;
            // Сумма построчной (атрибутированной) рекламы — используется как totals.adSpend
            // при активном фильтре по тегам, где полный период неприменим.
            $totals['adSpend'] += $adSpend;

            // Свод по тегам считаем по ВСЕМ листингам (как totals), до search-фильтра.
            if ($withTagSummary) {
                $summaryRows[] = [
                    'buyout' => $selfBuyouts ? $buyout : null,
                    'tags' => $tagsByListing[$listingId] ?? [],
                    'revenue' => $revenue,
                    'quantity' => $quantity,
                    'returnsQuantity' => $returnsQuantity,
                    'returnsTotal' => $returnsTotal,
                    'revenueWithSpp' => $knownRevenueWithSpp,
                    'vat' => $vat,
                    'sppMissingRows' => $sppMissingRows,
                    'vatMissingRows' => $vatMissingRows,
                    'costPriceTotal' => $costPriceTotal,
                    'stockCapitalRub' => $stockCapitalRub,
                    'commission' => $commission,
                    'logistics' => $logistics,
                    'otherCosts' => $otherCosts,
                    'adSpend' => $adSpend,
                ];
            }

            if (null === $normalizedSearch || $this->matchesSearch($row, $normalizedSearch)) {
                $items[] = $row;
            }
        }

        $abcRevenue = $this->abcPolicy->classify($abcRevenueBase, AbcClass::C);
        $abcProfit = $this->abcPolicy->classify($abcProfitBase, AbcClass::D);
        foreach ($items as $index => $item) {
            $items[$index]['abcRevenue'] = $abcRevenue[$item['listingId']]->value;
            $items[$index]['abcProfit'] = $abcProfit[$item['listingId']]->value;
        }

        // Sort by revenue DESC
        usort($items, static fn (array $a, array $b): int => $b['revenue'] <=> $a['revenue']);

        // Затраты без привязки к товару — отдельная строка и часть totals: без них «Итого»
        // расходилось с карточками над таблицей, которые считают все начисления. Под фильтром
        // по тегам строки нет — такие затраты к тегу не относятся (как и в карточках).
        $unallocated = null;
        if (!$tagFilterActive) {
            $statisticsTotal = (float) $this->adsFacade->getTotalAdCostForPeriod($companyId, $from, $to, $marketplace);
            $linkedStatistics = array_sum(array_intersect_key($adSpendByListing, array_flip($allListingIds)));
            $unallocated = $this->buildUnallocated(
                $companyId,
                $marketplace,
                $from,
                $to,
                round($statisticsTotal - $linkedStatistics, 2),
                array_sum($coveredByListing),
            );
        }
        if (null !== $unallocated) {
            $totals['commission'] += $unallocated['commission'];
            $totals['logistics'] += $unallocated['logistics'];
            $totals['otherCosts'] += $unallocated['otherCosts'];
            $totals['adSpend'] += $unallocated['adSpend'];
        }

        $totals['revenueWithSpp'] = $this->knownOrZero($totals['revenueWithSpp'], $totals['sppMissingRows']);

        // Round totals (computed from ALL listings before limit)
        foreach ($totals as $key => $val) {
            $totals[$key] = is_float($val) ? round($val, 2) : $val;
        }

        if ($selfBuyouts) {
            $totals += $buyoutTotal->columns($totals['quantity'], $totals['revenue'], $totals['adSpend']);
        }
        $effectiveAdSpend = $totals['adSpend'];
        $totalsNetSoldQty = $totals['quantity'] - $totals['returnsQuantity'];
        $totals['averageCheckRub'] = $this->averagePerNetSoldQty(
            (float) $totals['revenue'] - (float) $totals['returnsTotal'],
            $totalsNetSoldQty,
        );
        $totals['commissionAverageRub'] = $this->averagePerNetSoldQty((float) $totals['commission'], $totalsNetSoldQty);
        $totals['cacRub'] = $this->averagePerNetSoldQty($effectiveAdSpend, $totalsNetSoldQty);
        $totals['drrPercent'] = $totals['revenue'] > 0
            ? round($effectiveAdSpend / $totals['revenue'] * 100, 1)
            : null;
        $totals['totalCosts'] = round(
            $totals['commission'] + $totals['logistics'] + $totals['otherCosts'] + $effectiveAdSpend + $buyoutTotal->expense / 100,
            2,
        );
        $totals['profit'] = round(
            $totals['revenue'] - $totals['returnsTotal'] - $totals['vat'] - $totals['costPriceTotal']
            - $totals['commission'] - $totals['logistics'] - $totals['otherCosts'] - $effectiveAdSpend - $buyoutTotal->expense / 100,
            2,
        );
        $totals['profitUnit'] = $this->averagePerNetSoldQty((float) $totals['profit'], $totalsNetSoldQty);
        $totals['marginPercent'] = $totals['revenue'] > 0
            ? round($totals['profit'] / $totals['revenue'] * 100, 1)
            : null;
        $totals['roiPercent'] = $totals['costPriceTotal'] > 0
            ? round($totals['profit'] / $totals['costPriceTotal'] * 100, 1)
            : null;

        $totals['costPriceSold'] = round($costPriceSoldTotal, 2);
        $totals['costPriceReturns'] = round($costPriceReturnsTotal, 2);

        // Limit items for response; totals remain complete
        $items = \array_slice($items, 0, $limit);

        return [
            'items' => $items,
            'totals' => $totals,
            'unallocated' => $unallocated,
            'tagSummary' => $withTagSummary ? $this->buildTagSummary($summaryRows) : [],
            // Происхождение остатков: на какой момент они показаны и какие источники
            // отброшены как протухшие. Без этого прочерк в колонке остатка неотличим
            // от «данных по этому листингу просто нет».
            'stock' => [
                'snapshotDateBySource' => $stockOnDate->snapshotDateBySource,
                'staleSources' => $stockOnDate->staleSources,
            ],
        ];
    }

    /**
     * Агрегат по тегам. Листинг с несколькими тегами намеренно попадает в каждый бакет
     * (сумма по тегам может превышать итог — честная подпись, не взаимоисключающие группы);
     * листинги без тегов собираются в отдельный бакет «Без тегов».
     *
     * @param list<array<string, mixed>> $summaryRows
     *
     * @return list<array<string, mixed>>
     */
    private function buildTagSummary(array $summaryRows): array
    {
        $untaggedKey = '__untagged__';
        $buckets = [];

        foreach ($summaryRows as $row) {
            /** @var list<ListingTagDTO> $tags */
            $tags = $row['tags'];

            if ([] === $tags) {
                $this->accumulateSummaryBucket($buckets, $untaggedKey, null, 'Без тегов', $row);

                continue;
            }

            foreach ($tags as $tag) {
                $this->accumulateSummaryBucket($buckets, $tag->id, $tag->id, $tag->name, $row);
            }
        }

        $result = [];
        foreach ($buckets as $bucket) {
            $revenue = round($bucket['revenue'], 2);
            $returnsTotal = round($bucket['returnsTotal'], 2);
            $vat = round($bucket['vat'], 2);
            $costPriceTotal = round($bucket['costPriceTotal'], 2);
            $stockCapitalRub = $bucket['stockCapitalKnownCount'] > 0
                ? round($bucket['stockCapitalRub'], 2)
                : null;
            $commission = round($bucket['commission'], 2);
            $logistics = round($bucket['logistics'], 2);
            $otherCosts = round($bucket['otherCosts'], 2);
            $adSpend = round($bucket['adSpend'], 2);
            $buyout = $bucket['buyout'] ?? new UnitBuyouts();
            $totalCosts = round($commission + $logistics + $otherCosts + $adSpend + $buyout->expense / 100, 2);
            $profit = round($revenue - $returnsTotal - $vat - $costPriceTotal - $commission - $logistics - $otherCosts - $adSpend - $buyout->expense / 100, 2);
            $netSoldQty = $bucket['quantity'] - $bucket['returnsQuantity'];

            $result[] = [
                ...(isset($bucket['buyout']) ? $buyout->columns($bucket['quantity'], $revenue, $adSpend) : []),
                'tagId' => $bucket['tagId'],
                'name' => $bucket['name'],
                'listingsCount' => $bucket['listingsCount'],
                'revenue' => $revenue,
                'quantity' => $bucket['quantity'],
                'averageCheckRub' => $this->averagePerNetSoldQty($revenue - $returnsTotal, $netSoldQty),
                'returnsTotal' => $returnsTotal,
                'returnsQuantity' => $bucket['returnsQuantity'],
                'revenueWithSpp' => $this->knownOrZero($bucket['revenueWithSpp'], $bucket['sppMissingRows']),
                'vat' => $vat,
                'sppMissingRows' => $bucket['sppMissingRows'],
                'vatMissingRows' => $bucket['vatMissingRows'],
                'costPriceTotal' => $costPriceTotal,
                'stockCapitalRub' => $stockCapitalRub,
                'stockCapitalUnknownCount' => $bucket['stockCapitalUnknownCount'],
                'commission' => $commission,
                'commissionAverageRub' => $this->averagePerNetSoldQty($commission, $netSoldQty),
                'adSpend' => $adSpend,
                'cacRub' => $this->averagePerNetSoldQty($adSpend, $netSoldQty),
                'drrPercent' => $revenue > 0 ? round($adSpend / $revenue * 100, 1) : null,
                'logistics' => $logistics,
                'otherCosts' => $otherCosts,
                'totalCosts' => $totalCosts,
                'profit' => $profit,
                'marginPercent' => $revenue > 0 ? round($profit / $revenue * 100, 1) : null,
                'roiPercent' => $costPriceTotal > 0 ? round($profit / $costPriceTotal * 100, 1) : null,
            ];
        }

        // Тегированные бакеты по выручке DESC; «Без тегов» всегда последним.
        usort($result, static function (array $a, array $b): int {
            if (null === $a['tagId']) {
                return 1;
            }
            if (null === $b['tagId']) {
                return -1;
            }

            return $b['revenue'] <=> $a['revenue'];
        });

        return $result;
    }

    /**
     * @param array<string, array<string, mixed>> $buckets
     * @param array<string, mixed>                $row
     */
    private function accumulateSummaryBucket(array &$buckets, string $key, ?string $tagId, string $name, array $row): void
    {
        if (!isset($buckets[$key])) {
            $buckets[$key] = [
                'tagId' => $tagId,
                'name' => $name,
                'listingsCount' => 0,
                'revenue' => 0.0,
                'quantity' => 0,
                'returnsQuantity' => 0,
                'returnsTotal' => 0.0,
                'revenueWithSpp' => null,
                'vat' => 0.0,
                'sppMissingRows' => 0,
                'vatMissingRows' => 0,
                'costPriceTotal' => 0.0,
                'stockCapitalRub' => 0.0,
                'stockCapitalKnownCount' => 0,
                'stockCapitalUnknownCount' => 0,
                'commission' => 0.0,
                'logistics' => 0.0,
                'otherCosts' => 0.0,
                'adSpend' => 0.0,
            ];
        }

        if (null !== $row['buyout']) {
            $buckets[$key]['buyout'] ??= new UnitBuyouts();
            $buckets[$key]['buyout']->merge($row['buyout']);
        }
        ++$buckets[$key]['listingsCount'];
        $buckets[$key]['revenue'] += $row['revenue'];
        $buckets[$key]['quantity'] += $row['quantity'];
        $buckets[$key]['returnsQuantity'] += $row['returnsQuantity'];
        $buckets[$key]['returnsTotal'] += $row['returnsTotal'];
        $buckets[$key]['revenueWithSpp'] = $this->addKnown($buckets[$key]['revenueWithSpp'], $row['revenueWithSpp']);
        $buckets[$key]['vat'] += $row['vat'];
        $buckets[$key]['sppMissingRows'] += $row['sppMissingRows'];
        $buckets[$key]['vatMissingRows'] += $row['vatMissingRows'];
        $buckets[$key]['costPriceTotal'] += $row['costPriceTotal'];

        // Неизвестные значения в сумму не входят и считаются отдельно: иначе частичный
        // результат читался бы как полный.
        if (null !== $row['stockCapitalRub']) {
            $buckets[$key]['stockCapitalRub'] += $row['stockCapitalRub'];
            ++$buckets[$key]['stockCapitalKnownCount'];
        } else {
            ++$buckets[$key]['stockCapitalUnknownCount'];
        }
        $buckets[$key]['commission'] += $row['commission'];
        $buckets[$key]['logistics'] += $row['logistics'];
        $buckets[$key]['otherCosts'] += $row['otherCosts'];
        $buckets[$key]['adSpend'] += $row['adSpend'];
    }

    /**
     * @return array{commission: float, logistics: float, otherCosts: float, adSpend: float, totalCosts: float, profit: float, otherCostsBreakdown: list<array<string, mixed>>, allCostsBreakdown: list<array<string, mixed>>}|null
     */
    private function buildUnallocated(
        string $companyId,
        ?string $marketplace,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        float $unallocatedStatistics,
        float $coveredByListing,
    ): ?array {
        $rows = $this->marketplaceFacade->getUnallocatedCostAggregates($companyId, $marketplace, $from, $to);
        if ([] === $rows && 0.0 === $unallocatedStatistics) {
            return null;
        }

        $buckets = ['commission' => 0.0, 'logistics' => 0.0, 'other' => 0.0, 'ads' => $unallocatedStatistics];
        $categories = [];
        $payPerOrderStatistics = null;
        $usedCoverage = $coveredByListing;
        foreach ($rows as $row) {
            /** @var UnallocatedCostCategoryAggregateDTO $row */
            $net = (float) $row->netAmount;
            $costs = (float) $row->costsAmount;
            $orderAdCost = MarketplaceCostAnalyticsGroupResolver::isOzonOrderAdCost($row->marketplace, $row->categoryCode);
            if ($orderAdCost) {
                // Оплата за заказ из отчёта Ozon уже в рекламе листингов (adSpend): без товара остаётся
                // только часть учёта, которой в отчёте нет.
                $payPerOrderStatistics ??= (float) $this->adsFacade->getTotalAdCostForPeriod($companyId, $from, $to, MarketplaceType::OZON->value, AdSpendKind::PAY_PER_ORDER);
                $covered = $this->orderAdCoverage->withoutListing($net, $payPerOrderStatistics, $usedCoverage);
                $usedCoverage += $covered;
                $net -= $covered;
                $costs -= $covered;
            }
            $bucket = $this->groupResolver->resolveUnitBucket($row->marketplace, $row->categoryCode, $row->categoryName);
            $buckets[$bucket] += $net;
            $categories[] = [
                'marketplace' => $row->marketplace,
                'code' => $row->categoryCode,
                'name' => $orderAdCost ? MarketplaceCostAnalyticsGroupResolver::OZON_ORDER_AD_COST_NAME : $row->categoryName,
                'costsAmount' => round($costs, 2),
                'stornoAmount' => round((float) $row->stornoAmount, 2),
                'netAmount' => round($net, 2),
            ];
        }

        if (0.0 !== $unallocatedStatistics) {
            $categories[] = [
                'marketplace' => $marketplace,
                'code' => MarketplaceCostAnalyticsGroupResolver::UNALLOCATED_AD_STATISTICS,
                'name' => 'Реклама по статистике без привязки к товару',
                'costsAmount' => max(0.0, $unallocatedStatistics),
                'stornoAmount' => max(0.0, -$unallocatedStatistics),
                'netAmount' => $unallocatedStatistics,
            ];
        }

        $commission = round($buckets['commission'], 2);
        $logistics = round($buckets['logistics'], 2);
        $otherCosts = round($buckets['other'], 2);

        $adSpend = round($buckets['ads'], 2);
        $totalCosts = round($commission + $logistics + $otherCosts + $adSpend, 2);

        return [
            'commission' => $commission,
            'logistics' => $logistics,
            'otherCosts' => $otherCosts,
            'adSpend' => $adSpend,
            'totalCosts' => $totalCosts,
            // Выручки у строки нет, прибыль — минус её затраты: так прибыль строк складывается
            // в прибыль «Итого».
            'profit' => -$totalCosts,
            'otherCostsBreakdown' => $this->buildBreakdown($categories, true),
            'allCostsBreakdown' => $this->buildBreakdown($categories, false),
        ];
    }

    /** Сумма известных значений; null — не известно ни одно. */
    private function addKnown(?float $sum, ?float $value): ?float
    {
        return null === $value ? $sum : ($sum ?? 0.0) + $value;
    }

    /** Операций нет — 0; операции есть, но все без цены с СПП — null. */
    private function knownOrZero(?float $sum, int $missingRows): ?float
    {
        if (null === $sum) {
            return 0 === $missingRows ? 0.0 : null;
        }

        return round($sum, 2);
    }

    private function averagePerNetSoldQty(float $amount, int $netSoldQty): ?float
    {
        return $netSoldQty > 0 ? round($amount / $netSoldQty, 2) : null;
    }

    private function normalizeSearch(?string $search): ?string
    {
        $normalized = trim((string) $search);
        if ('' === $normalized) {
            return null;
        }

        return \mb_strtolower($normalized);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function matchesSearch(array $item, string $normalizedSearch): bool
    {
        foreach (['sku', 'sellerArticle', 'title'] as $field) {
            $value = $item[$field] ?? '';
            if (!is_scalar($value)) {
                continue;
            }

            if (str_contains(\mb_strtolower((string) $value), $normalizedSearch)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{marketplace: ?string, code: string, name: string, costsAmount: float, stornoAmount: float, netAmount: float}> $categories
     *
     * @return list<array<string, mixed>>
     */
    private function buildBreakdown(array $categories, bool $excludeUnitColumns): array
    {
        $grouped = [];
        foreach ($categories as $cat) {
            $marketplace = is_string($cat['marketplace']) ? $cat['marketplace'] : null;

            if ($excludeUnitColumns) {
                $unitBucket = $this->groupResolver->resolveUnitBucket($marketplace, $cat['code'], $cat['name']);
                if ('other' !== $unitBucket) {
                    continue;
                }
            }

            $group = $this->groupResolver->resolveBreakdownGroup($marketplace, $cat['code'], $cat['name']);

            if (!isset($grouped[$group])) {
                $grouped[$group] = [
                    'serviceGroup' => $group,
                    'costsAmount' => 0.0,
                    'stornoAmount' => 0.0,
                    'netAmount' => 0.0,
                    'categories' => [],
                ];
            }

            $grouped[$group]['costsAmount'] += $cat['costsAmount'];
            $grouped[$group]['stornoAmount'] += $cat['stornoAmount'];
            $grouped[$group]['netAmount'] += $cat['netAmount'];
            $categoryForResponse = $cat;
            unset($categoryForResponse['marketplace']);
            $grouped[$group]['categories'][] = $categoryForResponse;
        }

        $result = [];
        foreach ($grouped as $group) {
            $group['costsAmount'] = round($group['costsAmount'], 2);
            $group['stornoAmount'] = round($group['stornoAmount'], 2);
            $group['netAmount'] = round($group['netAmount'], 2);
            $result[] = $group;
        }

        usort($result, static fn (array $a, array $b): int => $b['netAmount'] <=> $a['netAmount']);

        return $result;
    }
}
