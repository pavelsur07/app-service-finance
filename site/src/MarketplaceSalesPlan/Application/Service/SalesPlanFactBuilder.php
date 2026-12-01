<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\Service;

use App\Marketplace\DTO\ListingMetaDTO;
use App\Marketplace\Facade\ListingTagFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceOrders\Application\DTO\OrderCohortRow;
use App\MarketplaceOrders\Facade\MarketplaceOrdersFacadeInterface;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactReport;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Domain\CohortMaturity;
use App\MarketplaceSalesPlan\Domain\ListingMatcher;
use App\MarketplaceSalesPlan\Domain\PlanFactCell;
use App\MarketplaceSalesPlan\Domain\SalesFigures;
use App\MarketplaceSalesPlan\Infrastructure\Query\SalesPlanQuery;
use App\Shared\Domain\ValueObject\Money;
use Symfony\Component\Clock\ClockInterface;

/**
 * Отчёт «РнП»: план (`msp_plan_day`) и факт по дню заказа (когорты `MarketplaceOrders`). Строка факта
 * находит листинг по SKU и размеру; не нашла — «Без листинга» канала, кроме фильтра по поиску и тегам; при
 * фильтре по SKU — только строки выбранных SKU (размер, которого нет среди листингов карточки).
 * Себестоимость факта — продано × цена листинга на день заказа. Итог = сумма строк любого вида.
 */
final readonly class SalesPlanFactBuilder
{
    private const string NO_LISTING = 'none:';

    public function __construct(
        private MarketplaceFacade $marketplace,
        private ListingTagFacade $tags,
        private SalesPlanQuery $query,
        private MarketplaceOrdersFacadeInterface $orders,
        private ClockInterface $clock,
    ) {
    }

    public function build(string $companyId, SalesPlanFactFilter $filter): SalesPlanFactReport
    {
        $today = new \DateTimeImmutable($this->clock->now()->format('Y-m-d'));
        $from = $filter->from->format('Y-m-d');
        $to = $filter->to->format('Y-m-d');
        $narrowed = '' !== $filter->search || [] !== $filter->tagIds || null !== $filter->listingId;
        $chosenSkus = [] === $filter->skus ? null : array_fill_keys($filter->skus, true);

        $cohorts = $this->orders->cohortRows($companyId, $filter->from, $filter->to, $filter->channel);
        $listingOf = $this->listingsOf($companyId, $cohorts);
        $planTotals = $this->query->totalsByListing($companyId, $from, $to);
        $meta = $this->allowedListings($companyId, $filter, [...array_keys($planTotals), ...array_filter($listingOf)]);
        $costs = $this->costs($companyId, $cohorts, $listingOf, $meta);

        /** @var array<string, PlanFactCell> $byDay */
        $byDay = [];
        /** @var array<string, PlanFactCell> $byListing */
        $byListing = [];
        $withoutCost = $withoutCostDays = [];
        foreach ($cohorts as $i => $row) {
            $listingId = $listingOf[$i];
            $hidden = null === $listingId
                ? $narrowed || (null !== $chosenSkus && !isset($chosenSkus[$row->channel.':'.$row->marketplaceSku]))
                : !isset($meta[$listingId]);
            if ($hidden) {
                continue;
            }
            $cost = $costs[$i] ?? null;
            if (null === $cost && $row->soldQty > 0) {
                $withoutCost[$listingId ?? self::NO_LISTING.$row->channel] = true;
                $withoutCostDays[$row->orderDate] = true;
            }
            $cell = new PlanFactCell(new SalesFigures(), new SalesFigures($row->soldQty, $row->soldAmountMinor, $cost ?? 0), $row->orderedQty, $row->inTransitQty, $row->cancelledQty);
            self::add($byDay, $row->orderDate, $cell);
            self::add($byListing, $listingId ?? self::NO_LISTING.$row->channel, $cell);
        }
        $planIds = array_values(array_filter(array_map('strval', array_keys($planTotals)), static fn (string $id): bool => isset($meta[$id])));
        foreach ($this->query->dailyTotals($companyId, $planIds, $from, $to) as $date => $plan) {
            self::add($byDay, (string) $date, new PlanFactCell(new SalesFigures($plan['qty'], $plan['amountMinor'], $plan['costMinor'])));
        }
        foreach ($planIds as $id) {
            self::add($byListing, $id, new PlanFactCell(new SalesFigures($planTotals[$id]['qty'], $planTotals[$id]['amountMinor'], $planTotals[$id]['costMinor'])));
        }

        $total = $toDate = new PlanFactCell();
        $maturingDays = 0;
        for ($day = $filter->from; $day <= $filter->to; $day = $day->modify('+1 day')) {
            $cell = $byDay[$day->format('Y-m-d')] ?? new PlanFactCell();
            $total = $total->merge($cell);
            if ($day < $today) {
                $toDate = $toDate->merge($cell);
            }
            if ($day <= $today && CohortMaturity::isOpen($day, $today)) {
                ++$maturingDays;
            }
        }
        $factSince = $this->factSince($companyId, $filter);
        // Строка «Динамики» складывает все маркетплейсы фильтра: факт полон с самого позднего начала. Маркетплейс
        // без факта вовсе мешает, только если в выборке есть его план (у компании без WB провалы Ozon видны).
        $planChannels = [];
        foreach ($planIds as $id) {
            $planChannels[$meta[$id]->marketplace] = true;
        }
        $factStart = $from;
        foreach ($factSince as $channel => $since) {
            $factStart = max($factStart, $since ?? (isset($planChannels[$channel]) ? '9999-12-31' : $from));
        }

        $gapDays = $this->gapDays($companyId, $filter, $factSince);
        $anyGapDays = array_merge([], ...array_values($gapDays));

        $rows = 'listings' === $filter->view
            ? $this->listingRows($filter, $byListing, $meta, $planTotals, $withoutCost, CohortMaturity::isOpen($filter->to, $today), $factSince, $gapDays)
            : self::periodRows($filter, $byDay, $today, $factStart, $withoutCostDays, $anyGapDays);

        return new SalesPlanFactReport($rows, $total, $toDate, $maturingDays, $factSince, [] !== $withoutCostDays, \count($anyGapDays));
    }

    /**
     * @param array<string, PlanFactCell> $cells
     */
    private static function add(array &$cells, string $key, PlanFactCell $cell): void
    {
        $cells[$key] = isset($cells[$key]) ? $cells[$key]->merge($cell) : $cell;
    }

    /**
     * @param list<OrderCohortRow> $cohorts
     *
     * @return array<int, ?string> индекс когорты → листинг
     */
    private function listingsOf(string $companyId, array $cohorts): array
    {
        $skus = [];
        foreach ($cohorts as $row) {
            $skus[$row->channel][$row->marketplaceSku] = true;
        }
        $found = [];
        foreach ($skus as $channel => $set) {
            foreach (array_chunk(array_map('strval', array_keys($set)), 1000) as $chunk) {
                foreach ($this->marketplace->findListingsByMarketplaceSkus($companyId, $channel, $chunk) as $sku => $listings) {
                    $found[$channel.'|'.$sku] = $listings;
                }
            }
        }
        $memo = [];
        $result = [];
        foreach ($cohorts as $i => $row) {
            $key = $row->channel.'|'.$row->marketplaceSku;
            $memo[$key.'|'.$row->size] ??= ListingMatcher::match($found[$key] ?? [], $row->size) ?? '';
            $result[$i] = '' === $memo[$key.'|'.$row->size] ? null : strtolower($memo[$key.'|'.$row->size]);
        }

        return $result;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, ListingMetaDTO> листинги, прошедшие фильтр канала, поиска, тегов и SKU
     */
    private function allowedListings(string $companyId, SalesPlanFactFilter $filter, array $ids): array
    {
        $allowedTags = [] === $filter->tagIds ? null : array_fill_keys(array_map(strtolower(...), $this->tags->listingIdsByTags($companyId, $filter->tagIds)), true);
        $allowedSkus = [] === $filter->skus ? null : array_fill_keys($filter->skus, true);
        $search = mb_strtolower($filter->search);
        $result = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            foreach ($this->marketplace->getListingsMetaByIds($companyId, $chunk) as $meta) {
                $id = strtolower($meta->id);
                if (isset(SalesPlanPageFilter::CHANNELS[$meta->marketplace])
                    && (null === $filter->channel || $meta->marketplace === $filter->channel)
                    && (null === $allowedTags || isset($allowedTags[$id]))
                    && (null === $allowedSkus || isset($allowedSkus[$meta->marketplace.':'.$meta->sku]))
                    && (null === $filter->listingId || strtolower($filter->listingId) === $id)
                    && ('' === $search || SalesPlanPageBuilder::matches($meta, $search))) {
                    $result[$id] = $meta;
                }
            }
        }

        return $result;
    }

    /**
     * ponytail: один запрос цен на каждый день с продажами (до 366 на отчёт за год); медленно — цены диапазоном дат.
     *
     * @param list<OrderCohortRow> $cohorts
     * @param array<int, ?string> $listingOf
     * @param array<string, ListingMetaDTO> $meta
     *
     * @return array<int, int> индекс когорты → себестоимость проданного, копейки; нет цены — нет ключа
     */
    private function costs(string $companyId, array $cohorts, array $listingOf, array $meta): array
    {
        $byDate = [];
        foreach ($cohorts as $i => $row) {
            if ($row->soldQty > 0 && null !== $listingOf[$i] && isset($meta[$listingOf[$i]])) {
                $byDate[$row->orderDate][$listingOf[$i]] = true;
            }
        }
        $prices = [];
        foreach ($byDate as $date => $ids) {
            foreach (array_chunk(array_map('strval', array_keys($ids)), 1000) as $chunk) {
                foreach ($this->marketplace->getCostPricesForListingsOnDate($companyId, $chunk, new \DateTimeImmutable((string) $date)) as $id => $price) {
                    $prices[$date.'|'.strtolower((string) $id)] = Money::fromString($price, 'RUB')->amountMinor();
                }
            }
        }
        $result = [];
        foreach ($cohorts as $i => $row) {
            $price = $prices[$row->orderDate.'|'.$listingOf[$i]] ?? null;
            if (null !== $price) {
                $result[$i] = $price * $row->soldQty;
            }
        }

        return $result;
    }

    /**
     * @return array<string, ?string> канал фильтра → первый день факта
     */
    private function factSince(string $companyId, SalesPlanFactFilter $filter): array
    {
        $channels = null === $filter->channel ? array_keys(SalesPlanPageFilter::CHANNELS) : [$filter->channel];
        $result = array_fill_keys($channels, null);
        foreach ($this->orders->coverage($companyId) as $coverage) {
            if (\array_key_exists($coverage->channel, $result)) {
                $result[$coverage->channel] = $coverage->firstDate;
            }
        }

        return $result;
    }

    /**
     * Дни периода, чей факт ещё не переведён: маркетплейс фильтра → день → true.
     *
     * @param array<string, ?string> $factSince маркетплейсы фильтра
     *
     * @return array<string, array<string, true>>
     */
    private function gapDays(string $companyId, SalesPlanFactFilter $filter, array $factSince): array
    {
        $result = [];
        foreach ($this->orders->gaps($companyId) as $gap) {
            if (!\array_key_exists($gap->channel, $factSince)) {
                continue;
            }
            $last = min($gap->toDate, $filter->to->format('Y-m-d'));
            for ($day = max(new \DateTimeImmutable($gap->fromDate), $filter->from); $day->format('Y-m-d') <= $last; $day = $day->modify('+1 day')) {
                $result[$gap->channel][$day->format('Y-m-d')] = true;
            }
        }

        return $result;
    }

    /**
     * @param array<string, PlanFactCell> $byDay
     * @param array<string, true> $withoutCostDays дни с продажей без себестоимости
     * @param array<string, true> $gapDays дни, чей факт ещё не переведён
     *
     * @return list<SalesPlanFactRow>
     */
    private static function periodRows(SalesPlanFactFilter $filter, array $byDay, \DateTimeImmutable $today, string $factStart, array $withoutCostDays, array $gapDays): array
    {
        /** @var array<string, array{\DateTimeImmutable, \DateTimeImmutable, PlanFactCell}> $buckets */
        $buckets = [];
        $noCost = $noFact = [];
        for ($day = $filter->from; $day <= $filter->to; $day = $day->modify('+1 day')) {
            $key = match ($filter->step) {
                'week' => $day->modify(sprintf('-%d days', (int) $day->format('N') - 1))->format('Y-m-d'),
                'month' => $day->format('Y-m'),
                default => $day->format('Y-m-d'),
            };
            $cell = $byDay[$day->format('Y-m-d')] ?? new PlanFactCell();
            if (isset($withoutCostDays[$day->format('Y-m-d')])) {
                $noCost[$key] = true;
            }
            if (isset($gapDays[$day->format('Y-m-d')])) {
                $noFact[$key] = true;
            }
            $buckets[$key] = isset($buckets[$key]) ? [$buckets[$key][0], $day, $buckets[$key][2]->merge($cell)] : [$day, $day, $cell];
        }

        $rows = [];
        foreach ($buckets as $key => [$start, $end, $cell]) {
            $label = match ($filter->step) {
                'week' => $start->format('d.m').'–'.$end->format('d.m.Y'),
                'month' => (new SalesPlanPageFilter((string) $key))->monthLabel(),
                default => $start->format('d.m.Y'),
            };
            $rows[] = new SalesPlanFactRow($label, $cell, CohortMaturity::isOpen($end, $today), $start->format('Y-m-d'), $end->format('Y-m-d'),
                withoutCost: isset($noCost[$key]), beforeFact: $start->format('Y-m-d') < $factStart || isset($noFact[$key]));
        }

        return $rows;
    }

    /**
     * @param array<string, PlanFactCell> $byListing
     * @param array<string, ListingMetaDTO> $meta
     * @param array<string, array{qty: int, amountMinor: int, costMinor: int, days: int}> $planTotals
     * @param array<string, true> $withoutCost
     * @param array<string, ?string> $factSince
     * @param array<string, array<string, true>> $gapDays маркетплейс → дни периода без перевода факта
     *
     * @return list<SalesPlanFactRow>
     */
    private function listingRows(SalesPlanFactFilter $filter, array $byListing, array $meta, array $planTotals, array $withoutCost, bool $maturing, array $factSince, array $gapDays): array
    {
        // Товар сверяется с началом факта своего маркетплейса; факта нет — весь период до факта.
        $beforeFact = static fn (string $channel): bool => $filter->from->format('Y-m-d') < ($factSince[$channel] ?? '9999-12-31') || isset($gapDays[$channel]);
        $rows = $tail = [];
        foreach ($byListing as $key => $cell) {
            $key = (string) $key;
            if (str_starts_with($key, self::NO_LISTING)) {
                $channel = substr($key, \strlen(self::NO_LISTING));
                $tail[] = new SalesPlanFactRow('Без листинга', $cell, $maturing, channel: $channel, withoutListing: true, withoutCost: isset($withoutCost[$key]), beforeFact: $beforeFact($channel));
                continue;
            }
            $listing = $meta[$key];
            $rows[] = new SalesPlanFactRow($listing->title ?? $listing->sku, $cell, $maturing, listingId: $key, channel: $listing->marketplace, sku: $listing->sku,
                supplierSku: $listing->supplierSku, size: $listing->size, outOfPlan: !isset($planTotals[$key]), withoutCost: isset($withoutCost[$key]), beforeFact: $beforeFact($listing->marketplace));
        }
        $sign = 'asc' === $filter->dir ? 1 : -1;
        usort($rows, static fn (SalesPlanFactRow $a, SalesPlanFactRow $b): int => $sign * (self::sortValue($a->cell, $filter->sort) <=> self::sortValue($b->cell, $filter->sort)) ?: [$a->label, $a->listingId] <=> [$b->label, $b->listingId]);
        usort($tail, static fn (SalesPlanFactRow $a, SalesPlanFactRow $b): int => $a->channel <=> $b->channel);

        return [...$rows, ...$tail];
    }

    private static function sortValue(PlanFactCell $cell, string $sort): float|int
    {
        return match ($sort) {
            'fact_qty' => $cell->fact->qty,
            'qty_dev' => $cell->qtyDeviation(),
            'qty_pct' => (float) ($cell->qtyCompletion() ?? -1),
            'plan_amount' => $cell->plan->amountMinor,
            'fact_amount' => $cell->fact->amountMinor,
            'amount_dev' => $cell->amountDeviation(),
            'amount_pct' => (float) ($cell->amountCompletion() ?? -1),
            'plan_gross' => $cell->plan->grossProfitMinor(),
            'fact_gross' => $cell->fact->grossProfitMinor(),
            'gross_dev' => $cell->grossProfitDeviation(),
            default => $cell->plan->qty,
        };
    }
}
