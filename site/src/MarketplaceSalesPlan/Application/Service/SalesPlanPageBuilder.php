<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Application\Service;

use App\Marketplace\DTO\ListingMetaDTO;
use App\Marketplace\DTO\ListingTagDTO;
use App\Marketplace\Facade\ListingTagFacade;
use App\Marketplace\Facade\MarketplaceFacade;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanExportRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanSkuOption;
use App\MarketplaceSalesPlan\Domain\SalesFigures;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Exception\SalesPlanListingNotFoundException;
use App\MarketplaceSalesPlan\Infrastructure\Query\SalesPlanQuery;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use App\Shared\Domain\ValueObject\Money;

/**
 * Данные вкладки «План»: активные листинги Ozon и WB компании и листинги с планом на месяц (в том числе
 * ушедшие в архив), их итоги месяца и выгрузка «листинг × день».
 */
final readonly class SalesPlanPageBuilder
{
    public function __construct(
        private MarketplaceFacade $marketplace,
        private ListingTagFacade $tags,
        private SalesPlanQuery $query,
    ) {
    }

    /**
     * Строки фильтра: сначала листинги с планом (больше штук — выше), затем остальные по артикулу.
     *
     * @return list<SalesPlanPageRow>
     */
    public function rows(string $companyId, SalesPlanPageFilter $filter): array
    {
        $totals = $this->query->totalsByListing($companyId, $filter->firstDay()->format('Y-m-d'), $filter->lastDay()->format('Y-m-d'));
        $ids = array_keys($totals);
        foreach ($this->marketplace->getActiveListings($companyId, $filter->channel) as $listing) {
            $ids[] = strtolower($listing->id);
        }
        $allowed = null;
        if ([] !== $filter->tagIds) {
            $allowed = array_fill_keys(array_map(strtolower(...), $this->tags->listingIdsByTags($companyId, $filter->tagIds)), true);
        }
        $search = mb_strtolower($filter->search);

        $rows = [];
        foreach (array_chunk(array_values(array_unique($ids)), 1000) as $chunk) {
            foreach ($this->marketplace->getListingsMetaByIds($companyId, $chunk) as $meta) {
                $id = strtolower($meta->id);
                if (!isset(SalesPlanPageFilter::CHANNELS[$meta->marketplace])
                    || (null !== $filter->channel && $meta->marketplace !== $filter->channel)
                    || (null !== $allowed && !isset($allowed[$id]))
                    || ('' !== $search && !self::matches($meta, $search))) {
                    continue;
                }
                $rows[] = self::pageRow($meta, $totals[$id] ?? null);
            }
        }
        usort($rows, static fn (SalesPlanPageRow $a, SalesPlanPageRow $b): int => [$b->plan->qty, $a->supplierSku ?? $a->sku, $a->listingId] <=> [$a->plan->qty, $b->supplierSku ?? $b->sku, $b->listingId]);

        return $rows;
    }

    /**
     * Строка одного листинга за месяц фильтра (боковая панель «План»): только листинг компании из набора вкладки —
     * активный Ozon/WB или с планом на месяц.
     */
    public function row(string $companyId, string $listingId, SalesPlanPageFilter $filter): SalesPlanPageRow
    {
        $meta = array_values($this->marketplace->getListingsMetaByIds($companyId, [$listingId]))[0] ?? null;
        if (null === $meta || !isset(SalesPlanPageFilter::CHANNELS[$meta->marketplace])) {
            throw new SalesPlanListingNotFoundException();
        }
        $total = $this->query->totalsByListing($companyId, $filter->firstDay()->format('Y-m-d'), $filter->lastDay()->format('Y-m-d'))[strtolower($meta->id)] ?? null;
        if (!$meta->isActive && null === $total) {
            throw new SalesPlanListingNotFoundException();
        }

        return self::pageRow($meta, $total);
    }

    /**
     * Варианты фильтра «SKU» вкладки «РнП»: SKU активных листингов Ozon и WB компании и листингов с планом за
     * период фильтра, только маркетплейса фильтра; выбранные SKU — всегда, даже без листинга. По маркетплейсу,
     * затем по артикулу.
     *
     * @return list<SalesPlanSkuOption>
     */
    public function skuOptions(string $companyId, SalesPlanFactFilter $filter): array
    {
        $ids = array_keys($this->query->totalsByListing($companyId, $filter->from->format('Y-m-d'), $filter->to->format('Y-m-d')));
        foreach ($this->marketplace->getActiveListings($companyId, $filter->channel) as $listing) {
            $ids[] = strtolower($listing->id);
        }
        $options = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $ids))), 1000) as $chunk) {
            foreach ($this->marketplace->getListingsMetaByIds($companyId, $chunk) as $meta) {
                if (isset(SalesPlanPageFilter::CHANNELS[$meta->marketplace]) && (null === $filter->channel || $meta->marketplace === $filter->channel)) {
                    $value = $meta->marketplace.':'.$meta->sku;
                    $options[$value] ??= new SalesPlanSkuOption($value, $meta->marketplace, $meta->sku, $meta->supplierSku, $meta->title);
                }
            }
        }
        foreach ($filter->skus as $value) {
            [$channel, $sku] = explode(':', $value, 2);
            $options[$value] ??= new SalesPlanSkuOption($value, $channel, $sku);
        }
        $options = array_values($options);
        usort($options, static fn (SalesPlanSkuOption $a, SalesPlanSkuOption $b): int => [$a->channel, $a->supplierSku ?? $a->sku, $a->sku] <=> [$b->channel, $b->supplierSku ?? $b->sku, $b->sku]);

        return $options;
    }

    /**
     * @return list<ListingTagDTO>
     */
    public function tags(string $companyId): array
    {
        return $this->tags->list($companyId);
    }

    /**
     * Файл плана: каждый листинг фильтра × каждый день месяца. День с планом — его значения, без плана —
     * пустые штуки и чек, себестоимость листинга на первый день месяца.
     *
     * @return list<SalesPlanExportRow>
     */
    public function exportRows(string $companyId, SalesPlanPageFilter $filter): array
    {
        $rows = $this->rows($companyId, $filter);
        if (\count($rows) * $filter->days() > SalesPlanXlsxReader::MAX_ROWS) {
            throw new InvalidSalesPlanException(sprintf('Под фильтр попадает больше %d строк «листинг × день». Сузьте фильтр и скачайте план частями.', SalesPlanXlsxReader::MAX_ROWS));
        }
        $ids = array_map(static fn (SalesPlanPageRow $row): string => $row->listingId, $rows);
        $from = $filter->firstDay();
        $cells = $this->query->cells($companyId, $ids, $from->format('Y-m-d'), $filter->lastDay()->format('Y-m-d'));
        $costs = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $costs += $this->marketplace->getCostPricesForListingsOnDate($companyId, $chunk, $from);
        }

        $result = [];
        foreach ($rows as $row) {
            $defaultCost = isset($costs[$row->listingId]) ? Money::fromString($costs[$row->listingId], 'RUB')->amountMinor() : null;
            for ($day = 0; $day < $filter->days(); ++$day) {
                $date = $from->modify(sprintf('+%d days', $day))->format('Y-m-d');
                $cell = $cells[$date.'|'.$row->listingId] ?? null;
                $figures = null === $cell ? null : new SalesFigures($cell['qty'], $cell['amountMinor'], $cell['costMinor']);
                $result[] = new SalesPlanExportRow(
                    $row->listingId,
                    $row->channel,
                    $row->supplierSku,
                    $row->sku,
                    $row->size ?? '',
                    $row->name,
                    $date,
                    $figures?->qty,
                    $figures?->averageCheckMinor(),
                    null === $figures ? $defaultCost : $figures->unitCostMinor(),
                );
            }
        }

        return $result;
    }

    /**
     * @param array{qty: int, amountMinor: int, costMinor: int, days: int}|null $total план листинга за месяц
     */
    private static function pageRow(ListingMetaDTO $meta, ?array $total): SalesPlanPageRow
    {
        return new SalesPlanPageRow(
            strtolower($meta->id),
            $meta->marketplace,
            $meta->sku,
            $meta->supplierSku,
            $meta->size,
            $meta->title,
            $meta->isActive,
            new SalesFigures($total['qty'] ?? 0, $total['amountMinor'] ?? 0, $total['costMinor'] ?? 0),
            $total['days'] ?? 0,
        );
    }

    /**
     * Поиск по SKU, артикулу и названию; `$search` — в нижнем регистре.
     */
    public static function matches(ListingMetaDTO $meta, string $search): bool
    {
        foreach ([$meta->sku, $meta->supplierSku, $meta->title] as $value) {
            if (null !== $value && str_contains(mb_strtolower($value), $search)) {
                return true;
            }
        }

        return false;
    }
}
