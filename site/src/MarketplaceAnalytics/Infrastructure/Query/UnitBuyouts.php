<?php

declare(strict_types=1);

namespace App\MarketplaceAnalytics\Infrastructure\Query;

use App\Marketplace\DTO\ListingRevenueWithSppDTO;
use App\Marketplace\DTO\ListingSalesAggregateDTO;
use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;
use App\Shared\Domain\ValueObject\Money;

/** Одна строка, тег или весь отбор. Складываем копейки, доли пересчитываем по базе отбора. */
final class UnitBuyouts
{
    public int $quantity = 0;
    public int $revenue = 0;
    public int $buyerPrice = 0;
    /** Оплата за товар целиком; `buyerPrice` — её часть, вычитаемая из известной выручки с СПП. */
    public int $payment = 0;
    public int $vat = 0;
    public int $costPrice = 0;
    public float $costQuantity = 0.0;
    public int $commission = 0;
    public int $logistics = 0;
    public int $acquiring = 0;
    private int $partnerLogistics = 0;
    public int $fee = 0;
    public int $loss = 0;
    public int $expense = 0;
    /** Часть `expense` с целью «Возврат товара»: в продвижение и ДРР не входит. */
    public int $goodsReturn = 0;

    /**
     * @param array<string, DirectSelfBuyout> $days
     * @param array<string, int>              $partnerDropoff
     */
    public function add(array $days, ListingSalesAggregateDTO $sale, ?ListingRevenueWithSppDTO $spp, array $partnerDropoff = []): void
    {
        if (array_sum(array_column($days, 'quantity')) > $sale->quantity) {
            return;
        }
        foreach ($days as $day => $a) {
            $prices = $spp->saleDays[$day] ?? null;
            if (null === $prices || $a->quantity > $prices['qty']) {
                continue;
            }
            $this->quantity += $a->quantity;
            $this->revenue += $a->revenue;
            $this->payment += $a->buyerPrice;
            $buyerPrice = $a->buyerPrice;
            $vat = $a->vat;
            // Та же доля штук за день, что в экономике SKU, но только от известных сумм Unit.
            $this->costPrice += self::share($prices['cost'], $a->quantity, $prices['qty']);
            $this->costQuantity += $prices['priced'] * $a->quantity / $prices['qty'];
            if ($prices['missing']) {
                // отметка с ценой знает свою оплату; вычесть больше известных сумм дня нельзя
                $buyerPrice = $a->priced ? min($buyerPrice, $prices['sales']) : self::share($prices['sales'], $a->quantity, $prices['qty']);
                $rate = $prices['rate'];
                $vat = self::share($prices['net'], $rate, 100 + $rate)
                    - self::share($prices['net'] - $buyerPrice, $rate, 100 + $rate);
            }
            $this->buyerPrice += $buyerPrice;
            $this->vat += $vat;
            $this->commission += $a->commission;
            $this->logistics += $a->logistics;
            // Unit относит последнюю милю (включая ПВЗ WB) и партнёрский Drop-off Ozon к прочим.
            $partner = $a->lastMile;
            if (isset($partnerDropoff[$day])) {
                $partner += self::share($partnerDropoff[$day], $a->quantity, $prices['qty']);
            }
            $this->partnerLogistics += $partner;
            $this->acquiring += $a->acquiring;
            $this->fee += $a->fee;
            $this->loss += $a->loss;
            $this->expense += $a->expense - $a->vat + $vat;
            $this->goodsReturn += $a->goodsReturnExpense;
            if ($vat !== $a->vat && $a->goodsReturnQuantity > 0) {
                // НДС пересчитан по известным ценам дня: целям — по штукам
                $this->goodsReturn += self::share($vat, $a->goodsReturnQuantity, $a->quantity) - self::share($a->vat, $a->goodsReturnQuantity, $a->quantity);
            }
        }
    }

    private static function share(int $amount, int $n, int $total): int
    {
        return Money::fromMinor($amount, 'RUB')->multiplyByRatio((string) $n, (string) $total)->amountMinor();
    }

    public function merge(self $other): void
    {
        foreach (get_object_vars($other) as $key => $value) {
            $this->{$key} += $value;
        }
    }

    /**
     * Состав `expense` в копейках, расход положительный: сумма статей равна `expense`. Нулевых статей нет.
     *
     * @return list<array{code: string, name: string, amount: int}>
     */
    public function expenseParts(): array
    {
        return array_values(array_filter([
            ['code' => 'payment', 'name' => 'Оплата за товар', 'amount' => $this->payment],
            ['code' => 'revenue', 'name' => 'Выручка самовыкупов', 'amount' => -$this->revenue],
            ['code' => 'commission', 'name' => 'Комиссия', 'amount' => $this->commission],
            ['code' => 'logistics', 'name' => 'Логистика, включая последнюю милю', 'amount' => $this->logistics],
            ['code' => 'acquiring', 'name' => 'Эквайринг', 'amount' => $this->acquiring],
            ['code' => 'vat', 'name' => 'НДС', 'amount' => $this->vat],
            ['code' => 'fee', 'name' => 'Вознаграждение', 'amount' => $this->fee],
            ['code' => 'loss', 'name' => 'Потеря товара', 'amount' => $this->loss],
        ], static fn (array $part): bool => 0 !== $part['amount']));
    }

    /** @return array{buyoutQty: int, buyoutShare: float|null, buyoutRevenue: float, buyoutPayment: float, buyoutCommission: float, buyoutLogistics: float, buyoutAcquiring: float, buyoutVat: float, buyoutCostPrice: float, buyoutFee: float, buyoutLoss: float, buyoutExpense: float, buyoutGoodsReturn: float, buyoutUnit: float|null, promotion: float, promotionDrr: float|null} */
    public function columns(int $organicQty, float $revenue, float $ads): array
    {
        $qty = $organicQty + $this->quantity;
        $promotion = round($ads + ($this->expense - $this->goodsReturn) / 100.0, 2);

        return [
            'buyoutQty' => $this->quantity,
            'buyoutShare' => $qty > 0 ? round(100 * $this->quantity / $qty, 2) : null,
            'buyoutRevenue' => $this->revenue / 100.0,
            'buyoutPayment' => $this->payment / 100.0,
            'buyoutCommission' => $this->commission / 100.0,
            'buyoutLogistics' => $this->logistics / 100.0,
            'buyoutAcquiring' => $this->acquiring / 100.0,
            'buyoutVat' => $this->vat / 100.0,
            'buyoutCostPrice' => $this->costPrice / 100.0,
            'buyoutFee' => $this->fee / 100.0,
            'buyoutLoss' => $this->loss / 100.0,
            'buyoutExpense' => $this->expense / 100.0,
            'buyoutGoodsReturn' => $this->goodsReturn / 100.0,
            'buyoutUnit' => $this->quantity > 0 ? round($this->expense / 100 / $this->quantity, 2) : null,
            'promotion' => $promotion,
            'promotionDrr' => $revenue > 0 ? round(100 * $promotion / $revenue, 2) : null,
        ];
    }

    /** @return array<string, float> поправки к расходам (расход положительный) */
    public function costChanges(): array
    {
        return array_filter([
            'commission' => -$this->commission / 100.0,
            'logistics' => ($this->partnerLogistics - $this->logistics) / 100.0,
            'other' => -($this->acquiring + $this->partnerLogistics) / 100.0,
            'buyout' => $this->expense / 100.0,
        ]);
    }
}
