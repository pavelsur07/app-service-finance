<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Application\Service;

use App\Company\Facade\VatRatesByMonth;
use App\Inventory\Facade\InventoryFacade;
use App\Marketplace\Facade\ListingCategoryFacadeInterface;
use App\Marketplace\Facade\ListingTagFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsGroup;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsReport;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsRow;
use App\MarketplaceEconomics\Domain\SkuMetrics;
use App\MarketplaceEconomics\Infrastructure\Query\SkuEconomicsQuery;
use App\Shared\Domain\AbcClass;
use App\Shared\Domain\AbcClassificationPolicy;

/**
 * Отчёт R1 из витрины: текущий и прошлый период той же длины, названия листингов, фильтр по тегам,
 * категории и поиску, сортировка. Итог без фильтра = кабинет (SKU + нераспределённое); с фильтром — Σ строк.
 * Режим «По категориям» группирует те же строки по категории листинга (определяется при чтении).
 */
final readonly class SkuEconomicsReportBuilder
{
    public function __construct(
        private SkuEconomicsQuery $query,
        private MarketplaceFacade $marketplace,
        private InventoryFacade $inventory,
        private ListingTagFacade $tags,
        private ListingCategoryFacadeInterface $categories,
        private VatRatesByMonth $vatRates,
        private AbcClassificationPolicy $abc,
    ) {
    }

    public function build(string $companyId, SkuEconomicsFilter $filter, bool $includeStock = false): SkuEconomicsReport
    {
        $days = (int) $filter->from->diff($filter->to)->days + 1;
        $previousTo = $filter->from->modify('-1 day');
        $previousFrom = $previousTo->modify(sprintf('-%d days', $days - 1));

        $current = $this->query->byListing($companyId, $filter->from, $filter->to, $filter->connectionRef, $filter->channel, $this->vatRates->rates($companyId, $filter->from, $filter->to), $filter->allocated, $filter->selfBuyouts);
        $previous = $this->query->byListing($companyId, $previousFrom, $previousTo, $filter->connectionRef, $filter->channel, $this->vatRates->rates($companyId, $previousFrom, $previousTo), $filter->allocated, $filter->selfBuyouts);
        $hasPrevious = !$filter->filtersListings() && isset($previous['']);
        $unallocated = $current[''] ?? new SkuMetrics();
        $previousUnallocated = $previous[''] ?? new SkuMetrics();
        unset($current[''], $previous['']);

        $coverage = $this->query->coverage($companyId, $filter->from, $filter->to);
        $stockNotes = [];
        if ($includeStock) {
            $stockNotes = $this->addStock($companyId, $filter, $coverage['connectionsByChannel'], $current);
        }
        // Тот же отбор применяется независимо к обоим периодам, включая выбывшие SKU.
        $listingIds = array_keys($filter->filtersListings() ? $current + $previous : $current);
        $meta = $this->marketplace->getListingsMetaByIds($companyId, array_map('strval', $listingIds));
        $tagged = [] === $filter->tagIds ? null : array_flip($this->tags->listingIdsByTags($companyId, $filter->tagIds, $filter->tagsMatchAll));
        $needle = mb_strtolower(trim($filter->search));
        // Категория и теги — колонки каждой строки: по одному запросу на отчёт, не на листинг.
        $categoryOf = $this->categories->categoriesForListings($companyId, array_map('strval', $listingIds));
        $categoryNames = [];
        foreach ($this->categories->list($companyId) as $category) {
            $categoryNames[$category->id] = $category->name;
        }

        $selected = $current;
        $previousOnly = array_diff_key($previous, $current);
        if (null !== $tagged) {
            $selected = array_intersect_key($selected, $tagged);
            $previousOnly = array_intersect_key($previousOnly, $tagged);
        }
        if ([] !== $filter->categories) {
            $inCategory = static fn (string $id): bool => \in_array($categoryOf[$id] ?? SkuEconomicsFilter::CATEGORY_NONE, $filter->categories, true);
            $selected = array_filter($selected, $inCategory, \ARRAY_FILTER_USE_KEY);
            $previousOnly = array_filter($previousOnly, $inCategory, \ARRAY_FILTER_USE_KEY);
        }
        $tagsOf = $this->tags->tagsForListings($companyId, array_map('strval', array_keys($selected)));

        // Поиск и пагинация меняют видимые строки, но сохраняют класс в выбранном наборе.
        $abcRevenue = $this->abc->classifyMinor(array_map(static fn (SkuMetrics $m): int => $m->revenue, $selected), AbcClass::C);
        $abcProfit = $filter->allocated ? $this->abc->classifyMinor(array_map(static fn (SkuMetrics $m): int => $m->full(), $selected), AbcClass::D) : [];

        $rows = [];
        $previousTotal = new SkuMetrics();
        foreach ($selected + $previousOnly as $listingId => $metrics) {
            $listingId = (string) $listingId;
            $item = $meta[$listingId] ?? null;
            if ('' !== $needle && !str_contains(mb_strtolower(implode(' ', [$item?->sku, $item?->title, $item?->supplierSku])), $needle)) {
                continue;
            }
            $hasPrevious = $hasPrevious || isset($previous[$listingId]);
            if (isset($previousOnly[$listingId])) {
                $previousTotal->merge($metrics);
                continue;
            }
            $rows[] = new SkuEconomicsRow(
                $listingId, $item->sku ?? '—', $item?->title, $item?->supplierSku, $metrics, $previous[$listingId] ?? new SkuMetrics(), $abcRevenue[$listingId], $abcProfit[$listingId] ?? null, $item?->marketplace,
                $categoryNames[$categoryOf[$listingId] ?? ''] ?? null,
                array_map(static fn ($tag): string => $tag->name, $tagsOf[$listingId] ?? []),
            );
        }

        $sort = $filter->sort;
        $direction = $filter->desc ? -1 : 1;
        usort($rows, static fn (SkuEconomicsRow $a, SkuEconomicsRow $b): int => self::compare(self::rowSortValue($sort, $a), self::rowSortValue($sort, $b), $direction) ?: strcmp($a->listingId, $b->listingId));

        $total = new SkuMetrics();
        foreach ($rows as $row) {
            $total->merge($row->current);
            $previousTotal->merge($row->previous);
        }
        if (!$filter->filtersListings()) {
            $total->merge($unallocated);
            $previousTotal->merge($previousUnallocated);
        }

        if ($total->stockMissingPrices() > 0) {
            $stockNotes[] = sprintf('Без цены на конец периода — %d SKU. Их остатки исключены из суммы в рублях.', $total->stockMissingPrices());
        }
        $groupBy = $filter->byCategory ? 'category' : ($filter->byTag ? 'tag' : null);
        $groups = null;
        $share = null;
        if ('category' === $groupBy) {
            $groups = $this->groups($rows, static fn (SkuEconomicsRow $r): array => [$categoryOf[$r->listingId] ?? ''], $categoryNames, 'Без категории', $sort, $direction);
            $all = array_sum(array_map(static fn (SkuEconomicsRow $r): int => $r->current->revenue, $rows));
            $categorized = array_sum(array_map(static fn (SkuEconomicsGroup $g): int => null === $g->id ? 0 : $g->current->revenue, $groups));
            $share = 0 === $all ? null : round($categorized * 100 / $all, 1);
        } elseif ('tag' === $groupBy) {
            $tagNames = [];
            foreach ($tagsOf as $listingTags) {
                foreach ($listingTags as $tag) {
                    $tagNames[$tag->id] = $tag->name;
                }
            }
            $groups = $this->groups($rows, static fn (SkuEconomicsRow $r): array => array_map(static fn ($tag): string => $tag->id, $tagsOf[$r->listingId] ?? []) ?: [''], $tagNames, 'Без тегов', $sort, $direction);
        }

        return new SkuEconomicsReport(
            $filter->from, $filter->to, $previousFrom, $previousTo, $rows,
            $filter->filtersListings() ? null : $unallocated,
            $total, $previousTotal, $coverage['connections'], $coverage['days'], $coverage['daysWithoutCostPrice'], $coverage['channels'],
            $groups, $share, $groupBy, $stockNotes, $hasPrevious,
        );
    }

    /**
     * Снимки хранятся по каналу. При неоднозначном кабинете его доля неизвестна.
     *
     * @param array<string, list<string>> $byChannel
     * @param array<string, SkuMetrics>   $current
     *
     * @return list<string>
     */
    private function addStock(string $companyId, SkuEconomicsFilter $filter, array $byChannel, array &$current): array
    {
        $notes = $quantities = [];
        foreach ($byChannel as $channel => $connections) {
            if (null !== $filter->channel && $channel !== $filter->channel) {
                continue;
            }
            $label = SkuEconomicsFilter::CHANNELS[$channel] ?? $channel;
            if (null !== $filter->connectionRef) {
                if (!\in_array($filter->connectionRef, $connections, true)) {
                    continue;
                }
                if (1 !== \count($connections)) {
                    $notes[] = $label.' — остатки доступны только по всем кабинетам вместе.';
                    continue;
                }
            }
            $stock = $this->inventory->getStockQtyByListingOnReportDate($companyId, $filter->to, $channel);
            $quantities += $stock->qtyByListingId;
            $notes[] = $label.' — '.match (true) {
                isset($stock->snapshotDateBySource[$channel]) => 'остатки на '.$stock->snapshotDateBySource[$channel].'.',
                isset($stock->staleSources[$channel]) => 'устаревшие остатки от '.$stock->staleSources[$channel].' исключены.',
                default => 'нет данных об остатках.',
            };
        }
        $prices = $this->marketplace->getCostPricesForListingsOnDate($companyId, array_keys($quantities), $filter->to);
        foreach ($quantities as $id => $qty) {
            if ($qty > 0 || isset($current[$id])) {
                $current[$id] ??= new SkuMetrics();
                $current[$id]->setStock($qty, $prices[$id] ?? null);
            }
        }

        return $notes;
    }

    /**
     * Строки (уже отсортированные) раскладываются по группам: категория — одна на листинг, тегов — несколько,
     * и листинг входит целиком в каждую свою группу. Группы сортируются по той же колонке (по колонке
     * листинга — по названию группы), группа без ключа последней. Показатели группы — сумма строк, проценты
     * считает SkuMetrics.
     *
     * @param list<SkuEconomicsRow>                   $rows
     * @param callable(SkuEconomicsRow): list<string> $keysOf    ключи групп строки, '' — без категории/тегов
     * @param array<string, string>                   $names     ключ → название
     * @param int                                     $direction 1 — по возрастанию, −1 — по убыванию
     *
     * @return list<SkuEconomicsGroup>
     */
    private function groups(array $rows, callable $keysOf, array $names, string $noneName, string $sort, int $direction): array
    {
        /** @var array<string, array{current: SkuMetrics, previous: SkuMetrics, rows: list<SkuEconomicsRow>}> $buckets */
        $buckets = [];
        foreach ($rows as $row) {
            foreach ($keysOf($row) as $key) {
                $buckets[$key] ??= ['current' => new SkuMetrics(), 'previous' => new SkuMetrics(), 'rows' => []];
                $buckets[$key]['current']->merge($row->current);
                $buckets[$key]['previous']->merge($row->previous);
                $buckets[$key]['rows'][] = $row;
            }
        }

        $groups = [];
        foreach ($buckets as $key => $bucket) {
            $key = (string) $key;
            $groups[] = new SkuEconomicsGroup(
                '' === $key ? null : $key,
                $names[$key] ?? $noneName,
                $bucket['current'],
                $bucket['previous'],
                $bucket['rows'],
            );
        }
        $value = static fn (SkuEconomicsGroup $g): int|float|string|null => \in_array($sort, SkuEconomicsFilter::LISTING_SORTS, true)
            ? mb_strtolower($g->name)
            : self::metricSortValue($sort, $g->current);
        usort($groups, static fn (SkuEconomicsGroup $a, SkuEconomicsGroup $b): int => (null === $a->id) <=> (null === $b->id)
            ?: self::compare($value($a), $value($b), $direction)
            ?: strcmp($a->name, $b->name));

        return $groups;
    }

    /** Пустое значение — в конце при любом направлении. */
    private static function compare(int|float|string|null $a, int|float|string|null $b, int $direction): int
    {
        if (null === $a || null === $b) {
            return (null === $a) <=> (null === $b);
        }

        // Текст — естественным порядком: `<=>` сравнивает числовые строки как числа, остальные — побайтно,
        // и на смеси («451», «1984», «20 лет») порядок перестаёт быть порядком.
        return $direction * (\is_string($a) && \is_string($b) ? strnatcmp($a, $b) : $a <=> $b);
    }

    /** Значение колонки листинга: текст без учёта регистра, пустой — как отсутствующий. */
    private static function rowSortValue(string $sort, SkuEconomicsRow $row): int|float|string|null
    {
        $text = static fn (?string $value): ?string => null === $value || '' === $value ? null : mb_strtolower($value);

        return match ($sort) {
            'supplierSku' => $text($row->supplierSku),
            'sku' => $text($row->sku),
            // на экране — название, а без него артикул продавца
            'title' => $text($row->title) ?? $text($row->supplierSku),
            'category' => $text($row->category),
            'tags' => $text(implode(', ', $row->tags)),
            // A — лучший класс: «по убыванию» ставит его первым, как большее число
            'abcRevenue' => -\ord($row->abcRevenue->value),
            'abcProfit' => null === $row->abcProfit ? null : -\ord($row->abcProfit->value),
            default => self::metricSortValue($sort, $row->current),
        };
    }

    /**
     * Значение показателя для сортировки. Затраты в каноне со знаком «−», поэтому идут по величине расхода:
     * «по убыванию» — самый большой расход сверху. Неизвестная колонка — СМ2, порядок по умолчанию.
     */
    private static function metricSortValue(string $sort, SkuMetrics $m): int|float|null
    {
        return match ($sort) {
            'returnsQty' => $m->returnsQty,
            'returnsAmount' => -$m->returnsAmount,
            'stockQty' => $m->stockQty(),
            'stockValue' => $m->stockValue(),
            'totalCosts' => -$m->totalCosts(),
            'roi' => $m->roi(),
            'md1PerUnit' => $m->md1PerUnit(),
            'md2PerUnit' => $m->md2PerUnit(),
            'fullPerUnit' => $m->fullPerUnit(),
            'commissionPerUnit' => $m->commissionPerUnit(),
            'advertising' => -$m->advertising,
            'advertisingPct' => $m->expensePct($m->advertising),
            'subscriptions' => -$m->subscriptions,
            'subscriptionsPct' => $m->expensePct($m->subscriptions),
            'otherPromotion' => -$m->otherPromotion(),
            'otherPromotionPct' => $m->expensePct($m->otherPromotion()),
            'sales' => $m->salesQty,
            'revenue' => $m->revenue,
            'revenueWithSpp' => $m->revenueWithSpp(),
            'spp' => $m->spp,
            'vat' => -$m->vat,
            'revenueNet' => $m->revenueNet(),
            'costPrice' => -$m->costPrice,
            'costPriceSold' => -$m->costPriceSold(),
            'costPriceSoldPct' => $m->costPriceSoldPct(),
            'costPriceReturns' => $m->costPriceReturns,
            'costPriceReturnsPct' => $m->costPriceReturnsPct(),
            'costPriceSelfBuyout' => $m->costPriceSelfBuyout,
            'gross' => $m->gross(),
            'commission' => -$m->commission,
            'commissionPct' => $m->expensePct($m->commission),
            'logisticsTo' => -$m->logisticsTo,
            'logisticsToPct' => $m->expensePct($m->logisticsTo),
            'logisticsBack' => -$m->logisticsBack,
            'logisticsBackPct' => $m->expensePct($m->logisticsBack),
            'acquiring' => -$m->acquiring,
            'acquiringPct' => $m->expensePct($m->acquiring),
            'otherMd1' => -$m->otherMd1,
            'otherMd1Pct' => $m->expensePct($m->otherMd1),
            'md1' => $m->md1(),
            'md1Pct' => $m->percentOfRevenue($m->md1()),
            'ads' => -$m->ads,
            'drr' => $m->drr(),
            'md2Pct' => $m->percentOfRevenue($m->md2()),
            'overhead' => -$m->overhead,
            'full' => $m->full(),
            'fullPct' => $m->percentOfRevenue($m->full()),
            'costPricePerUnit' => $m->costPricePerUnit(),
            'logisticsPerUnit' => $m->logisticsPerUnit(),
            'cacPerUnit' => $m->cacPerUnit(),
            'averageCheck' => $m->averageCheck(),
            'selfBuyoutQty' => $m->selfBuyoutQty,
            'selfBuyout' => -$m->selfBuyout,
            'selfBuyoutPerUnit' => $m->selfBuyoutPerUnit(),
            'selfBuyoutShare' => $m->selfBuyoutShare(),
            'goodsReturn' => -$m->goodsReturn,
            default => $m->md2(),
        };
    }
}
