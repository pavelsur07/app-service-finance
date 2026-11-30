<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

/**
 * Продажи за период: штуки, сумма до СПП и себестоимость в копейках. Средние — с округлением до копейки,
 * при нуле штук — `null` (на экране «—»).
 */
final readonly class SalesFigures
{
    public function __construct(
        public int $qty = 0,
        public int $amountMinor = 0,
        public int $costMinor = 0,
    ) {
    }

    public function add(self $other): self
    {
        return new self($this->qty + $other->qty, $this->amountMinor + $other->amountMinor, $this->costMinor + $other->costMinor);
    }

    public function averageCheckMinor(): ?int
    {
        return self::perUnit($this->amountMinor, $this->qty);
    }

    public function unitCostMinor(): ?int
    {
        return self::perUnit($this->costMinor, $this->qty);
    }

    public function grossProfitMinor(): int
    {
        return $this->amountMinor - $this->costMinor;
    }

    private static function perUnit(int $minor, int $qty): ?int
    {
        if (0 === $qty) {
            return null;
        }
        $sign = $minor < 0 ? -1 : 1;

        // Половина копейки — вверх по модулю.
        return $sign * intdiv(2 * abs($minor) + $qty, 2 * $qty);
    }
}
