<?php

declare(strict_types=1);

namespace App\MarketplaceAnalytics\Infrastructure\Query;

use App\Marketplace\DTO\ListingSalesAggregateDTO;
use App\MarketplaceEconomics\Application\DTO\DirectSelfBuyout;

/** Одна строка, тег или весь отбор. Складываем копейки, доли пересчитываем по базе отбора. */
final class UnitBuyouts
{
    public int $quantity = 0;
    public int $revenue = 0;
    public int $buyerPrice = 0;
    public int $vat = 0;
    public int $costPrice = 0;
    public int $commission = 0;
    public int $logistics = 0;
    public int $acquiring = 0;
    public int $fee = 0;
    public int $loss = 0;
    public int $expense = 0;

    public function add(DirectSelfBuyout $a, ListingSalesAggregateDTO $sale, bool $missingVat): void
    {
        if ($a->quantity > $sale->quantity) {
            return;
        }
        $this->quantity += $a->quantity;
        $this->revenue += $a->revenue;
        $this->buyerPrice += $a->buyerPrice;
        // Не сторнируем отсутствующие в Unit НДС и себестоимость.
        $this->vat += $missingVat ? 0 : $a->vat;
        $this->costPrice += min($a->costPrice, (int) round((float) $sale->costPriceTotal * 100));
        $this->commission += $a->commission;
        $this->logistics += $a->logistics;
        $this->acquiring += $a->acquiring;
        $this->fee += $a->fee;
        $this->loss += $a->loss;
        $this->expense += $a->expense - ($missingVat ? $a->vat : 0);
    }

    public function merge(self $other): void
    {
        foreach (get_object_vars($other) as $key => $value) {
            $this->{$key} += $value;
        }
    }

    /** @return array{buyoutQty: int, buyoutShare: float|null, buyoutRevenue: float, buyoutCommission: float, buyoutLogistics: float, buyoutFee: float, buyoutLoss: float, buyoutExpense: float, buyoutUnit: float|null, promotion: float, promotionDrr: float|null} */
    public function columns(int $organicQty, float $revenue, float $ads): array
    {
        $qty = $organicQty + $this->quantity;
        $promotion = round($ads + $this->expense / 100.0, 2);

        return [
            'buyoutQty' => $this->quantity,
            'buyoutShare' => $qty > 0 ? round(100 * $this->quantity / $qty, 2) : null,
            'buyoutRevenue' => $this->revenue / 100.0,
            'buyoutCommission' => $this->commission / 100.0,
            'buyoutLogistics' => $this->logistics / 100.0,
            'buyoutFee' => $this->fee / 100.0,
            'buyoutLoss' => $this->loss / 100.0,
            'buyoutExpense' => $this->expense / 100.0,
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
            'logistics' => -$this->logistics / 100.0,
            'other' => -$this->acquiring / 100.0,
            'buyout' => $this->expense / 100.0,
        ]);
    }
}
