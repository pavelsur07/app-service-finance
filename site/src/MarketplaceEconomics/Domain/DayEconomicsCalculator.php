<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

use App\MarketplaceOperations\Application\DTO\OperationRecord;
use App\MarketplaceOperations\Enum\CascadeLevel;
use App\MarketplaceOperations\Enum\OperationKind;

/**
 * Витрина дня кабинета из операций канона (`stages/stage-5.md` §2.2). Чистая функция.
 *
 * - строки канона — по листингу × виду, уровень из `OperationKind::level()`;
 * - себестоимость (D5) — цена на дату × штуки, двумя строками уровня `cost_price`: продано (`cost_price`, минус) и
 *   возвращено (`cost_price_return`, плюс); их сумма — нетто дня;
 * - реклама без SKU (итог канона) — каждый вид по долям SKU в статистике легаси своего вида
 *   (клики — `legacy_clicks_share`, оплата за заказ — `legacy_order_share`); нет статистики — без SKU;
 * - прочее продвижение (СМ2) без SKU и без своей статистики (подписки, Premium) — по выручке, своим `measure`;
 * - хранение без SKU — по остатку на дату (`stock_share`), нет остатков — по выручке; уровень СМ3;
 * - логистика до покупателя без SKU (`logistics_to*`: drop-off, последняя миля…) — по отгруженным штукам
 *   (`sales_qty_share`), плата идёт за отправление; нет штук — по выручке;
 * - прочие прямые (СМ1) без SKU — по выручке SKU за день (`revenue_share`, D3); каждый вид своим `measure` на СМ1:
 *   у SKU затрата в той же статье и на том же уровне, что в итоге кабинета, «Нераспределено» не путает уровни;
 * - общие (OVERHEAD) без SKU — по выручке SKU за день (`revenue_share`).
 *
 * Разнесение пишется парой: доля на SKU и обратная строка без SKU, поэтому Σ строк (без
 * себестоимости и справочных) = Σ канона, а строки без SKU — нераспределённый остаток.
 */
final class DayEconomicsCalculator
{
    public const COST_PRICE = 'cost_price';
    public const COST_PRICE_RETURN = 'cost_price_return';
    public const ADS_ALLOCATED = 'ads_allocated';
    public const STORAGE_SHARE = 'storage_share';
    public const OVERHEAD_SHARE = 'overhead_share';

    public const KEY_ADS = [
        'ads_cpc' => 'legacy_clicks_share',
        'ads_pay_per_order' => 'legacy_order_share',
    ];
    public const KEY_STOCK = 'stock_share';
    public const KEY_REVENUE = 'revenue_share';
    /** Отгруженные штуки SKU за день (продажи без вычета возвратов) — для платы за отправление. */
    public const KEY_SALES_QTY = 'sales_qty_share';

    /**
     * @param list<OperationRecord> $operations
     * @param array<string, string> $costPrices listingId => цена за штуку, десятичная строка
     * @param array<string, array<string, string>> $adSpend вид канона (`ads_cpc`, `ads_pay_per_order`) => listingId => реклама SKU в статистике легаси (только доли)
     * @param array<string, float> $stock listingId => остаток, шт
     */
    public function calculate(array $operations, array $costPrices, array $adSpend, array $stock): DayEconomics
    {
        $currency = 'RUB';
        /** @var array<string, array{listing: ?string, kind: OperationKind, amount: int, qty: ?int}> $groups */
        $groups = [];
        $revenue = [];
        $soldQty = $returnedQty = $shippedQty = [];
        $canon = $storagePool = $overheadPool = 0;
        $adsPools = $md1Pools = [];

        foreach ($operations as $op) {
            // ponytail: витрина в рублях — у кабинетов РФ другой валюты нет; чужая валюта роняет день, а не считает неверно
            if ($op->currency !== $currency) {
                throw new \DomainException(sprintf('MarketplaceEconomics: валюта %s не поддерживается', $op->currency));
            }
            $level = $op->kind->level();
            $key = ($op->listingId ?? '').'|'.$op->kind->value;
            $group = $groups[$key] ?? ['listing' => $op->listingId, 'kind' => $op->kind, 'amount' => 0, 'qty' => null];
            $group['amount'] += $op->amountMinor;
            if (null !== $op->quantity) {
                $group['qty'] = ($group['qty'] ?? 0) + abs($op->quantity);
            }
            $groups[$key] = $group;

            if (CascadeLevel::INFO !== $level) {
                $canon += $op->amountMinor;
            }
            if (null !== $op->listingId) {
                if (CascadeLevel::REVENUE === $level) {
                    $revenue[$op->listingId] = ($revenue[$op->listingId] ?? 0) + $op->amountMinor;
                    if (OperationKind::RETURN === $op->kind) {
                        $returnedQty[$op->listingId] = ($returnedQty[$op->listingId] ?? 0) + abs($op->quantity ?? 0);
                    } else {
                        $soldQty[$op->listingId] = ($soldQty[$op->listingId] ?? 0) + abs($op->quantity ?? 0);
                    }
                    if (OperationKind::SALE === $op->kind) {
                        $shippedQty[$op->listingId] = ($shippedQty[$op->listingId] ?? 0) + abs($op->quantity ?? 0);
                    }
                }
                continue;
            }
            match (true) {
                CascadeLevel::MD2 === $level => $adsPools[$op->kind->value] = ($adsPools[$op->kind->value] ?? 0) + $op->amountMinor,
                OperationKind::STORAGE === $op->kind => $storagePool += $op->amountMinor,
                CascadeLevel::MD1 === $level => $md1Pools[$op->kind->value] = ($md1Pools[$op->kind->value] ?? 0) + $op->amountMinor,
                CascadeLevel::OVERHEAD === $level => $overheadPool += $op->amountMinor,
                // выручка без листинга (SKU не нашёлся) и справочные остаются без SKU
                default => null,
            };
        }

        $lines = [];
        foreach ($groups as $group) {
            $lines[] = new EconomicsLine($group['listing'], $group['kind']->value, EconomicsLevel::fromCascade($group['kind']->level()), $group['amount'], $group['qty']);
        }

        $costPriceMinor = $withoutCostPrice = 0;
        $costListings = array_keys(array_filter($soldQty) + array_filter($returnedQty));
        sort($costListings, \SORT_STRING);
        foreach ($costListings as $listingId) {
            $price = $costPrices[$listingId] ?? null;
            if (null === $price) {
                ++$withoutCostPrice;
                continue;
            }
            foreach ([self::COST_PRICE => [-1, $soldQty[$listingId] ?? 0], self::COST_PRICE_RETURN => [1, $returnedQty[$listingId] ?? 0]] as $measure => [$sign, $qty]) {
                if (0 !== $qty) {
                    $amount = $sign * (int) bcmul(bcmul($price, '100', 2), (string) $qty, 0);
                    $costPriceMinor += $amount;
                    $lines[] = new EconomicsLine((string) $listingId, $measure, EconomicsLevel::COST_PRICE, $amount, $qty);
                }
            }
        }

        $revenueWeights = array_map('strval', array_filter($revenue, static fn (int $r): bool => $r > 0));
        $stockWeights = array_map(static fn (float $q): string => (string) $q, array_filter($stock, static fn (float $q): bool => $q > 0));

        ksort($adsPools);
        foreach ($adsPools as $kind => $pool) {
            $key = self::KEY_ADS[$kind] ?? null;
            if (null !== $key) {
                $weights = array_filter($adSpend[$kind] ?? [], static fn (string $v): bool => 1 === bccomp($v, '0', 2));
                array_push($lines, ...$this->allocate($pool, $weights, self::ADS_ALLOCATED, EconomicsLevel::MD2, $key));
            } else {
                array_push($lines, ...$this->allocate($pool, $revenueWeights, $kind, EconomicsLevel::MD2, self::KEY_REVENUE));
            }
        }
        $shippedWeights = array_map('strval', array_filter($shippedQty, static fn (int $q): bool => $q > 0));
        ksort($md1Pools);
        foreach ($md1Pools as $kind => $pool) {
            array_push($lines, ...(str_starts_with($kind, 'logistics_to') && [] !== $shippedWeights
                ? $this->allocate($pool, $shippedWeights, $kind, EconomicsLevel::MD1, self::KEY_SALES_QTY)
                : $this->allocate($pool, $revenueWeights, $kind, EconomicsLevel::MD1, self::KEY_REVENUE)));
        }
        array_push(
            $lines,
            ...([] !== $stockWeights
                ? $this->allocate($storagePool, $stockWeights, self::STORAGE_SHARE, EconomicsLevel::OVERHEAD, self::KEY_STOCK)
                : $this->allocate($storagePool, $revenueWeights, self::STORAGE_SHARE, EconomicsLevel::OVERHEAD, self::KEY_REVENUE)),
            ...$this->allocate($overheadPool, $revenueWeights, self::OVERHEAD_SHARE, EconomicsLevel::OVERHEAD, self::KEY_REVENUE),
        );

        $unallocated = 0;
        foreach ($lines as $line) {
            if (null === $line->listingId && EconomicsLevel::INFO !== $line->level) {
                $unallocated += $line->amountMinor;
            }
        }

        return new DayEconomics($lines, $canon, $unallocated, $costPriceMinor, $withoutCostPrice, $currency);
    }

    /**
     * Сумма по весам методом наибольшего остатка: Σ долей = сумма до копейки, порядок по листингу.
     * Пара — доли на SKU и обратная строка без SKU. Нет весов или суммы — ничего.
     *
     * @param array<string, string> $weights listingId => вес > 0
     *
     * @return list<EconomicsLine>
     */
    private function allocate(int $total, array $weights, string $measure, EconomicsLevel $level, string $key): array
    {
        if (0 === $total || [] === $weights) {
            return [];
        }
        ksort($weights, \SORT_STRING);
        $sum = '0';
        foreach ($weights as $w) {
            $sum = bcadd($sum, $w, 6);
        }

        $shares = $fractions = [];
        $assigned = 0;
        foreach ($weights as $listingId => $w) {
            $exact = bcdiv(bcmul((string) $total, $w, 6), $sum, 6);
            $base = (int) bcadd($exact, '0', 0); // усечение к нулю
            $shares[$listingId] = $base;
            $fractions[$listingId] = abs((float) bcsub($exact, (string) $base, 6));
            $assigned += $base;
        }
        $left = $total - $assigned;
        arsort($fractions);
        foreach (array_keys($fractions) as $listingId) {
            if (0 === $left) {
                break;
            }
            $unit = $left > 0 ? 1 : -1;
            $shares[$listingId] += $unit;
            $left -= $unit;
        }

        $lines = [];
        foreach ($shares as $listingId => $amount) {
            if (0 !== $amount) {
                $lines[] = new EconomicsLine((string) $listingId, $measure, $level, $amount, null, $key);
            }
        }
        $lines[] = new EconomicsLine(null, $measure, $level, -$total, null, $key);

        return $lines;
    }
}
