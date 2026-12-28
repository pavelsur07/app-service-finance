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
 * себестоимости, справочных и внешних) = Σ канона, а строки без SKU — нераспределённый остаток.
 *
 * Самовыкуп (`SelfBuyoutMark`, ключ `self_buyout`): с ценой продавца n = min(отмечено, продано по этой цене) и берутся
 * операции этих продаж (`SalePrices`), а не связанные ни с продажей, ни с возвратом — по штукам; продаж по цене нет — ничего.
 * Без цены n = min(отмечено, продано SKU за день); доля n / продано
 * строк SKU видов `SELF_BUYOUT_KINDS` — минусом в своей статье, плюсом (кроме справочных) в `self_buyout` СМ2.
 * Вне канона (`external`): оплата за товар = −(доля продажи − доля СПП и соинвестирования), вознаграждение
 * агента × n / отмечено, себестоимость не вернувшегося товара. Себестоимость n штук сторнируется строкой
 * `cost_price` с ключом; `costPriceMinor` дня (ОПиУ) не меняется — юридически это продажа.
 * Доли пулов, разнесённые на SKU (`POOL_KEYS`), делятся пропорционально штукам: n / продано — обратной строкой той же
 * статьи и уровня и плюсом в `self_buyout` СМ2, ключ `self_buyout_pool`; СМ3 SKU не меняется.
 * Цель отметки (`SelfBuyoutPurpose`) суммы не меняет, только ключи: у возврата товара — `self_buyout_return` и
 * `self_buyout_return_pool`; отметки разных целей делят продажи дня подряд, без пересечения.
 */
final class DayEconomicsCalculator
{
    public const COST_PRICE = 'cost_price';
    public const COST_PRICE_RETURN = 'cost_price_return';
    public const ADS_ALLOCATED = 'ads_allocated';
    public const STORAGE_SHARE = 'storage_share';
    public const OVERHEAD_SHARE = 'overhead_share';
    public const SELF_BUYOUT = 'self_buyout';
    public const KEY_SELF_BUYOUT = 'self_buyout';
    /** Доля пулов, разнесённых на SKU, которая приходится на штуки самовыкупа (пара: обратная строка + `self_buyout` СМ2). */
    public const KEY_SELF_BUYOUT_POOL = 'self_buyout_pool';
    /** Те же строки у выкупа ради возврата товара: ключ отделяет его расходы от продвижения (`SelfBuyoutPurpose`). */
    public const KEY_GOODS_RETURN = 'self_buyout_return';
    public const KEY_GOODS_RETURN_POOL = 'self_buyout_return_pool';
    /** Статья расходов на возврат товара в `SkuMetrics::costDetails()`; в витрине их вид — `self_buyout`. */
    public const GOODS_RETURN = 'self_buyout_return';
    /** Ключи строк переноса самовыкупа для SQL: вид «как в отчёте МП» и затраты гейта их не видят. */
    public const SELF_BUYOUT_KEYS_SQL = "('self_buyout', 'self_buyout_pool', 'self_buyout_return', 'self_buyout_return_pool')";
    /** Прямой перенос обеих целей, без доли пулов. */
    public const SELF_BUYOUT_DIRECT_KEYS_SQL = "('self_buyout', 'self_buyout_return')";

    /** Виды канона SKU, доля которых у самовыкупа уходит из продаж: сама продажа и затраты на неё. */
    private const SELF_BUYOUT_KINDS = [
        OperationKind::SALE, OperationKind::SPP, OperationKind::COINVESTMENT, OperationKind::COMMISSION,
        OperationKind::COMMISSION_BRAND, OperationKind::LOGISTICS_TO, OperationKind::LOGISTICS_TO_LAST_MILE,
        OperationKind::LOGISTICS_TO_DROPOFF, OperationKind::LOGISTICS_TO_HANDOVER, OperationKind::ACQUIRING,
    ];

    public const KEY_ADS = [
        'ads_cpc' => 'legacy_clicks_share',
        'ads_pay_per_order' => 'legacy_order_share',
    ];
    public const KEY_STOCK = 'stock_share';
    public const KEY_REVENUE = 'revenue_share';
    /** Отгруженные штуки SKU за день (продажи без вычета возвратов) — для платы за отправление. */
    public const KEY_SALES_QTY = 'sales_qty_share';
    /** Ключи разнесения пулов без SKU на SKU: доля самовыкупа в них — стоимость самовыкупа. */
    private const POOL_KEYS = ['legacy_clicks_share', 'legacy_order_share', self::KEY_STOCK, self::KEY_REVENUE, self::KEY_SALES_QTY];

    /**
     * @param list<OperationRecord>                $operations
     * @param array<string, string>                $costPrices  listingId => цена за штуку, десятичная строка
     * @param array<string, array<string, string>> $adSpend     вид канона (`ads_cpc`, `ads_pay_per_order`) => listingId => реклама SKU в статистике легаси (только доли)
     * @param array<string, float>                 $stock       listingId => остаток, шт
     * @param array<string, list<SelfBuyoutMark>>  $selfBuyouts listingId => отметки самовыкупа дня: одна без цены или с разными ценами
     */
    public function calculate(array $operations, array $costPrices, array $adSpend, array $stock, array $selfBuyouts = []): DayEconomics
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

        $pools = [];
        foreach ($lines as $line) {
            if (null !== $line->listingId && \in_array($line->allocationKey, self::POOL_KEYS, true)) {
                $pools[$line->listingId][] = $line;
            }
        }
        array_push($lines, ...$this->selfBuyouts($selfBuyouts, $operations, $groups, $shippedQty, $costPrices, $pools));

        $unallocated = 0;
        foreach ($lines as $line) {
            if (null === $line->listingId && EconomicsLevel::INFO !== $line->level) {
                $unallocated += $line->amountMinor;
            }
        }

        return new DayEconomics($lines, $canon, $unallocated, $costPriceMinor, $withoutCostPrice, $currency);
    }

    /**
     * @param array<string, list<SelfBuyoutMark>>                                                 $marks
     * @param list<OperationRecord>                                                               $operations
     * @param array<string, array{listing: ?string, kind: OperationKind, amount: int, qty: ?int}> $groups
     * @param array<string, int>                                                                  $shippedQty
     * @param array<string, string>                                                               $costPrices
     * @param array<string, list<EconomicsLine>>                                                  $pools      listingId => доли пулов, разнесённые на SKU
     *
     * @return list<EconomicsLine>
     */
    private function selfBuyouts(array $marks, array $operations, array $groups, array $shippedQty, array $costPrices, array $pools): array
    {
        ksort($marks, \SORT_STRING);
        $priced = array_filter($marks, static fn (array $listingMarks): bool => [] !== array_filter($listingMarks, static fn (SelfBuyoutMark $mark): bool => null !== $mark->salePriceMinor));
        $byListing = [];
        foreach ([] === $priced ? [] : $operations as $op) {
            if (null !== $op->listingId && isset($priced[$op->listingId])) {
                $byListing[$op->listingId][] = $op;
            }
        }
        $lines = [];
        foreach ($marks as $listingId => $listingMarks) {
            $listingId = (string) $listingId;
            $sold = $shippedQty[$listingId] ?? 0;
            $prices = new SalePrices($byListing[$listingId] ?? []);
            $taken = 0; // штук уже перенесено отметками дня: доли «по штукам» продолжают друг друга
            $takenAt = []; // то же по цене: у отметок разных целей она может совпасть
            foreach ($listingMarks as $mark) {
                $price = $mark->salePriceMinor;
                $available = null === $price ? $sold : ($prices->units()[$price] ?? 0);
                $before = null === $price ? 0 : ($takenAt[$price] ?? 0);
                $n = min($mark->quantity, $available - $before, $sold - $taken);
                if ($n <= 0) {
                    continue;
                }
                $key = $mark->purpose->allocationKey();
                $poolKey = $mark->purpose->poolKey();
                $byUnits = static fn (int $amount): int => self::partAfter($amount, $taken, $n, $sold);
                $moved = $buyerPrice = 0;
                foreach (self::SELF_BUYOUT_KINDS as $kind) {
                    $part = null === $price
                        ? $byUnits($groups[$listingId.'|'.$kind->value]['amount'] ?? 0)
                        : self::partAfter($prices->linked($kind, $price), $before, $n, $available) + $byUnits($prices->unlinked($kind));
                    // штуки продажи переносятся и при нулевой денежной доле
                    if (0 === $part && OperationKind::SALE !== $kind) {
                        continue;
                    }
                    $info = CascadeLevel::INFO === $kind->level();
                    $lines[] = new EconomicsLine($listingId, $kind->value, EconomicsLevel::fromCascade($kind->level()), -$part, OperationKind::SALE === $kind ? -$n : null, $key);
                    $moved += $info ? 0 : $part;
                    // цена покупателя: продажа за вычетом СПП и соинвестирования
                    $buyerPrice += match (true) {
                        OperationKind::SALE === $kind => $part,
                        $info => -$part,
                        default => 0,
                    };
                }
                if (0 !== $moved) {
                    $lines[] = new EconomicsLine($listingId, self::SELF_BUYOUT, EconomicsLevel::MD2, $moved, null, $key);
                }
                // доли пулов — пропорционально штукам: n из проданных за день
                $pooled = 0;
                foreach ($pools[$listingId] ?? [] as $pool) {
                    $part = $byUnits($pool->amountMinor);
                    if (0 === $part) {
                        continue;
                    }
                    // реклама записана общим видом ads_allocated, ключ называет вид — обратная строка сразу в своём виде
                    $measure = self::ADS_ALLOCATED === $pool->measure ? (string) (array_search($pool->allocationKey, self::KEY_ADS, true) ?: $pool->measure) : $pool->measure;
                    $lines[] = new EconomicsLine($listingId, $measure, $pool->level, -$part, null, $poolKey);
                    $pooled += $part;
                }
                if (0 !== $pooled) {
                    $lines[] = new EconomicsLine($listingId, self::SELF_BUYOUT, EconomicsLevel::MD2, $pooled, null, $poolKey);
                }

                $external = -$buyerPrice - self::part($mark->agentFeeMinor, $n, $mark->quantity);
                $costPrice = $costPrices[$listingId] ?? null;
                if (null !== $costPrice) {
                    $cost = (int) bcmul(bcmul($costPrice, '100', 2), (string) $n, 0);
                    $lines[] = new EconomicsLine($listingId, self::COST_PRICE, EconomicsLevel::COST_PRICE, $cost, -$n, $key);
                    if (!$mark->goodsReturned && \count($listingMarks) > 1) {
                        // у отметок дня судьба товара может различаться: потеря — своей строкой без штук (`SkuEconomicsQuery::directSelfBuyouts`)
                        $lines[] = new EconomicsLine($listingId, self::SELF_BUYOUT, EconomicsLevel::EXTERNAL, -$cost, null, $key);
                    } elseif (!$mark->goodsReturned) {
                        $external -= $cost;
                    }
                }
                $lines[] = new EconomicsLine($listingId, self::SELF_BUYOUT, EconomicsLevel::EXTERNAL, $external, $n, $key);
                $taken += $n;
                if (null !== $price) {
                    $takenAt[$price] = $before + $n;
                }
            }
        }

        return $lines;
    }

    /** Доля `n` штук после уже взятых `$before`: доли подряд идущих отметок в сумме дают ровно долю всех их штук. */
    public static function partAfter(int $amount, int $before, int $n, int $of): int
    {
        return self::part($amount, $before + $n, $of) - self::part($amount, $before, $of);
    }

    /** amount × n / of (n ≤ of) до копейки, половина — от нуля; произведение — BCMath, без переполнения int. */
    public static function part(int $amount, int $n, int $of): int
    {
        if ($n === $of) {
            return $amount;
        }
        // знак после запятой отброшен к нулю: «≥ ,5» не меняется, поэтому ±0,5 и усечение — округление от нуля
        $exact = bcdiv(bcmul((string) $amount, (string) $n, 0), (string) $of, 1);

        return (int) bcadd($exact, $amount < 0 ? '-0.5' : '0.5', 0);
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
