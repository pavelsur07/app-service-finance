<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

/**
 * План и факт продаж одной клетки отчёта (день, неделя, месяц или товар за период) и справочно — заказы
 * Ozon (`null` — данных нет: WB или не было заказов Ozon). Формулы — `TASK.md` §5.
 */
final readonly class PlanFactCell
{
    public function __construct(
        public SalesFigures $plan = new SalesFigures(),
        public SalesFigures $fact = new SalesFigures(),
        public ?int $orderedQty = null,
        public ?int $inTransitQty = null,
        public ?int $cancelledQty = null,
    ) {
    }

    public function merge(self $other): self
    {
        return new self(
            $this->plan->add($other->plan),
            $this->fact->add($other->fact),
            self::sum($this->orderedQty, $other->orderedQty),
            self::sum($this->inTransitQty, $other->inTransitQty),
            self::sum($this->cancelledQty, $other->cancelledQty),
        );
    }

    public function qtyDeviation(): int
    {
        return $this->fact->qty - $this->plan->qty;
    }

    public function amountDeviation(): int
    {
        return $this->fact->amountMinor - $this->plan->amountMinor;
    }

    public function grossProfitDeviation(): int
    {
        return $this->fact->grossProfitMinor() - $this->plan->grossProfitMinor();
    }

    /** Процент выполнения с одним знаком («70.0»); план 0 — `null`. */
    public function qtyCompletion(): ?string
    {
        return self::percent($this->fact->qty, $this->plan->qty);
    }

    public function amountCompletion(): ?string
    {
        return self::percent($this->fact->amountMinor, $this->plan->amountMinor);
    }

    private static function percent(int $fact, int $plan): ?string
    {
        if ($plan <= 0) {
            return null;
        }
        // Десятые доли процента, половина — вверх по модулю; bcmath — без переполнения на больших суммах.
        $tenths = bcdiv(bcadd(bcmul('2000', (string) abs($fact)), (string) $plan), bcmul('2', (string) $plan), 0);

        return sprintf('%s%s.%s', $fact < 0 ? '-' : '', '' === substr($tenths, 0, -1) ? '0' : substr($tenths, 0, -1), substr($tenths, -1));
    }

    private static function sum(?int $a, ?int $b): ?int
    {
        return null === $a && null === $b ? null : (int) $a + (int) $b;
    }
}
