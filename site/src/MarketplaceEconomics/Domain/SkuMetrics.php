<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

use App\MarketplaceOperations\Enum\OperationKind;
use App\Shared\Domain\ValueObject\Money;

/**
 * Показатели SKU (или кабинета) за период, копейки со знаком канона: выручка «+», затраты «−».
 * Уровни (`REPORTS.md` §1; на экранах — СМ1/СМ2/СМ3 шаблона ОПиУ `pl_templates/marketplace.json`):
 * выручка без НДС = выручка + НДС (НДС — от выручки с СПП); gross = выручка без НДС + себестоимость;
 * md1 (СМ1) = gross + затраты СМ1; md2 (СМ2) = md1 + реклама + возврат товара выкупом; full (СМ3) = md2 + склад и прочие МП.
 * Проценты уровней — от выручки до СПП.
 */
final class SkuMetrics
{
    public int $salesQty = 0;
    public int $returnsQty = 0;
    public int $returnsAmount = 0;
    public int $revenue = 0;
    /** Нетто: продано минус возвращено покупателями минус самовыкупы. */
    public int $costPrice = 0;
    /** Возврат себестоимости («+») по возвратам покупателей — часть `costPrice`. */
    public int $costPriceReturns = 0;
    /** Возврат себестоимости («+») по самовыкупам — часть `costPrice`. */
    public int $costPriceSelfBuyout = 0;
    public int $commission = 0;
    public int $logisticsTo = 0;
    public int $logisticsBack = 0;
    public int $acquiring = 0;
    public int $otherMd1 = 0;
    public int $ads = 0;
    public int $advertising = 0;
    public int $subscriptions = 0;
    /** @var array<string, int> статья витрины → копейки */
    private array $costs = [];
    public int $overhead = 0;
    /** СПП и соинвестирование — справочно, в уровни не входят. */
    public int $spp = 0;
    /** НДС к уплате с выручки с СПП, знак затраты (возвраты больше продаж — «+»); считает `SkuEconomicsQuery`. */
    public int $vat = 0;
    /**
     * Вознаграждение и потеря товара по обеим целям. В продвижение входит только рекламная часть.
     */
    public int $selfBuyout = 0;
    public int $selfBuyoutQty = 0;
    /** Часть `selfBuyout` с целью «Возврат товара»: в СМ2 своей статьёй, но не в продвижении, ДРР и CAC. */
    public int $goodsReturn = 0;

    // Остаток — на конец периода. Суммируются только известные значения, в тысячных долях штуки.
    private int $stockMilli = 0;
    private int $stockMinor = 0;
    private int $stockKnown = 0;
    private int $stockPriced = 0;

    public function setStock(float $quantity, ?string $price): void
    {
        $this->stockKnown = 1;
        $this->stockMilli = (int) round($quantity * 1000);
        $this->stockPriced = null !== $price || 0 === $this->stockMilli ? 1 : 0;
        $this->stockMinor = null === $price ? 0 : Money::fromString($price, 'RUB')->multiplyByRatio((string) $this->stockMilli, '1000')->amountMinor();
    }

    public function stockQty(): ?float
    {
        return 0 === $this->stockKnown ? null : $this->stockMilli / 1000;
    }

    public function stockValue(): ?int
    {
        return 0 === $this->stockPriced ? null : $this->stockMinor;
    }

    public function stockMissingPrices(): int
    {
        return $this->stockKnown - $this->stockPriced;
    }

    public function add(string $measure, EconomicsLevel $level, int $amount, int $quantity, ?string $allocationKey = null): void
    {
        // Витрина хранит технические переносы для сверки. В отчёте расходы остаются в исходных статьях.
        if (\in_array($allocationKey, [DayEconomicsCalculator::KEY_SELF_BUYOUT_POOL, DayEconomicsCalculator::KEY_GOODS_RETURN_POOL], true)) {
            return;
        }
        if (\in_array($allocationKey, [DayEconomicsCalculator::KEY_SELF_BUYOUT, DayEconomicsCalculator::KEY_GOODS_RETURN], true)) {
            if (EconomicsLevel::MD1 === $level || EconomicsLevel::MD2 === $level) {
                return;
            }
            // external содержит минус оплату покупателя, вознаграждение и потерю.
            // Исключаем оплату по её составляющим, независимо от порядка строк и группировки.
            if (EconomicsLevel::REVENUE === $level || EconomicsLevel::INFO === $level) {
                $this->addBuyoutExpense(EconomicsLevel::REVENUE === $level ? -$amount : $amount, $allocationKey);
            }
            if (EconomicsLevel::EXTERNAL === $level) {
                $this->selfBuyoutQty += $quantity;
                $this->addBuyoutExpense($amount, $allocationKey);

                return;
            }
        }

        if (EconomicsLevel::MD2 === $level) {
            // Парные строки распределения кликов и заказов записаны под общим видом ads_allocated.
            if (DayEconomicsCalculator::ADS_ALLOCATED === $measure && null !== $allocationKey) {
                $kind = array_search($allocationKey, DayEconomicsCalculator::KEY_ADS, true);
                if (false !== $kind) {
                    $measure = $kind;
                }
            }
            if (isset(DayEconomicsCalculator::KEY_ADS[$measure]) || DayEconomicsCalculator::ADS_ALLOCATED === $measure) {
                $this->advertising += $amount;
            } elseif (\in_array($measure, [OperationKind::SUBSCRIPTION->value, OperationKind::PROMO_PREMIUM->value], true)) {
                $this->subscriptions += $amount;
            }
        }
        if (\in_array($level, [EconomicsLevel::MD1, EconomicsLevel::MD2, EconomicsLevel::OVERHEAD, EconomicsLevel::EXTERNAL], true)) {
            $this->costs[$measure] = ($this->costs[$measure] ?? 0) + $amount;
        }

        match ($level) {
            EconomicsLevel::REVENUE => $this->revenue += $amount,
            EconomicsLevel::COST_PRICE => $this->costPrice += $amount,
            EconomicsLevel::MD2, EconomicsLevel::EXTERNAL => $this->ads += $amount,
            EconomicsLevel::OVERHEAD => $this->overhead += $amount,
            // удержание WB за рекламу (`ads_settlement`) — тоже справочное, но не скидка покупателю
            EconomicsLevel::INFO => \in_array($measure, [OperationKind::SPP->value, OperationKind::COINVESTMENT->value], true) ? $this->spp += $amount : null,
            EconomicsLevel::MD1 => match (true) {
                str_starts_with($measure, 'commission') => $this->commission += $amount,
                str_starts_with($measure, 'logistics_to') => $this->logisticsTo += $amount,
                str_starts_with($measure, 'logistics_back') => $this->logisticsBack += $amount,
                'acquiring' === $measure => $this->acquiring += $amount,
                default => $this->otherMd1 += $amount,
            },
        };
        if (EconomicsLevel::COST_PRICE === $level) {
            if (DayEconomicsCalculator::COST_PRICE_RETURN === $measure) {
                $this->costPriceReturns += $amount;
            } elseif (\in_array($allocationKey, [DayEconomicsCalculator::KEY_SELF_BUYOUT, DayEconomicsCalculator::KEY_GOODS_RETURN], true)) {
                $this->costPriceSelfBuyout += $amount;
            }
        }
        if ('sale' === $measure) {
            $this->salesQty += $quantity;
        } elseif ('return' === $measure) {
            $this->returnsQty += $quantity;
            $this->returnsAmount += $amount;
        }
    }

    private function addBuyoutExpense(int $amount, string $key): void
    {
        $this->selfBuyout += $amount;
        if (DayEconomicsCalculator::KEY_GOODS_RETURN === $key) {
            $this->goodsReturn += $amount;
        } else {
            $this->ads += $amount;
        }
        $this->costs[$key] = ($this->costs[$key] ?? 0) + $amount;
    }

    public function merge(self $other): void
    {
        foreach (get_object_vars($other) as $field => $value) {
            if (\is_int($value)) {
                $this->{$field} += $value;
            }
        }
        foreach ($other->costs as $measure => $amount) {
            $this->costs[$measure] = ($this->costs[$measure] ?? 0) + $amount;
        }
    }

    /** @return array<string, int> */
    public function costDetails(): array
    {
        $costs = array_filter($this->costs);
        ksort($costs);

        return $costs;
    }

    public static function costLabel(string $measure): string
    {
        return match ($measure) {
            DayEconomicsCalculator::ADS_ALLOCATED => 'Доля рекламы',
            DayEconomicsCalculator::STORAGE_SHARE => 'Доля хранения',
            DayEconomicsCalculator::OVERHEAD_SHARE => 'Доля общих расходов МП',
            DayEconomicsCalculator::SELF_BUYOUT => 'Самовыкупы',
            DayEconomicsCalculator::GOODS_RETURN => 'Возврат товара выкупом',
            default => OperationKind::tryFrom($measure)?->label() ?? $measure,
        };
    }

    public function otherPromotion(): int
    {
        return $this->ads - $this->advertising - $this->subscriptions - ($this->selfBuyout - $this->goodsReturn);
    }

    /** Себестоимость всех продаж, включая самовыкупы, до возвратов (знак затраты). */
    public function costPriceSold(): int
    {
        return $this->costPrice - $this->costPriceReturns - $this->costPriceSelfBuyout;
    }

    public function costPriceSoldPct(): ?float
    {
        return $this->expensePct($this->costPriceSold());
    }

    public function costPriceReturnsPct(): ?float
    {
        return $this->percentOfRevenue($this->costPriceReturns, 2);
    }

    /** Расход в каноне отрицателен, компенсация уменьшает долю. */
    public function expensePct(int $amount): ?float
    {
        return $this->percentOfRevenue(-$amount, 2);
    }

    /** Цена покупателя: выручка за вычетом СПП и соинвестирования (`DATA.md` §9.2). */
    public function revenueWithSpp(): int
    {
        return $this->revenue - $this->spp;
    }

    public function revenueNet(): int
    {
        return $this->revenue + $this->vat;
    }

    public function gross(): int
    {
        return $this->revenueNet() + $this->costPrice;
    }

    public function md1(): int
    {
        return $this->gross() + $this->commission + $this->logisticsTo + $this->logisticsBack + $this->acquiring + $this->otherMd1;
    }

    public function md2(): int
    {
        return $this->md1() + $this->ads + $this->goodsReturn;
    }

    public function full(): int
    {
        return $this->md2() + $this->overhead;
    }

    /** Доля от выручки, %; нет выручки — null. */
    public function percentOfRevenue(int $amount, int $precision = 1): ?float
    {
        return $this->revenue > 0 ? round($amount * 100 / $this->revenue, $precision) : null;
    }

    /** Расходы МП со знаком канона включая компенсации, без себестоимости и НДС. */
    public function totalCosts(): int
    {
        return $this->full() - $this->gross();
    }

    public function commissionPerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->commission, '-1');
    }

    public function md1PerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->md1(), '1');
    }

    public function md2PerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->md2(), '1');
    }

    public function fullPerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->full(), '1');
    }

    public function costPricePerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->costPrice, '-1');
    }

    public function logisticsPerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->logisticsTo + $this->logisticsBack, '-1');
    }

    public function cacPerUnit(): ?int
    {
        return $this->amountPerNetUnit($this->ads, '-1');
    }

    /** Средний чек в копейках по выручке до СПП, с учётом возвратов. */
    public function averageCheck(): ?int
    {
        return $this->amountPerNetUnit($this->revenue, '1');
    }

    /** Расходы передаются с множителем −1, поскольку в каноне у них отрицательный знак. */
    private function amountPerNetUnit(int $amount, string $multiplier): ?int
    {
        $quantity = $this->salesQty - $this->returnsQty;

        return 0 === $quantity ? null : Money::fromMinor($amount, 'RUB')->multiplyByRatio($multiplier, (string) $quantity)->amountMinor();
    }

    /** Стоимость одного самовыкупа, ₽ в копейках (положительная — расход); без самовыкупов — null. */
    public function selfBuyoutPerUnit(): ?int
    {
        return 0 === $this->selfBuyoutQty ? null : Money::fromMinor($this->selfBuyout, 'RUB')->multiplyByRatio('-1', (string) $this->selfBuyoutQty)->amountMinor();
    }

    /** Доля самовыкупов в проданных штуках (органика + самовыкупы), %; нет продаж — null. */
    public function selfBuyoutShare(): ?float
    {
        $all = $this->salesQty + $this->selfBuyoutQty;

        return $all > 0 ? round($this->selfBuyoutQty * 100 / $all, 1) : null;
    }

    /** ДРР, % — реклама к выручке. */
    public function drr(): ?float
    {
        return $this->percentOfRevenue(-$this->ads);
    }

    /** ROI, % — полная прибыль к себестоимости. */
    public function roi(): ?float
    {
        return $this->costPrice < 0 ? round($this->full() * 100 / -$this->costPrice, 1) : null;
    }
}
