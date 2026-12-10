<?php

declare(strict_types=1);

namespace App\Inventory\Application\DTO;

/**
 * Оценка отчёта «Остатки» себестоимостью по всему фильтру. Ключ — `source_sku` строки отчёта
 * (`''` для строки без SKU); SKU без себестоимости в массивах нет. Суммы — decimal-строки до копейки.
 */
final readonly class StockReportValuation
{
    /**
     * @param array<array-key, string> $costPrices себестоимость единицы
     * @param array<array-key, string> $values остаток × себестоимость
     */
    public function __construct(
        public array $costPrices,
        public array $values,
        public string $totalValue,
        /** SKU с остатком, но без себестоимости: итог по ним неполный. */
        public int $skusWithoutCost,
    ) {
    }

    public function costPrice(?string $sku): ?string
    {
        return $this->costPrices[$sku ?? ''] ?? null;
    }

    public function value(?string $sku): ?string
    {
        return $this->values[$sku ?? ''] ?? null;
    }

    /**
     * @param iterable<?string> $skus SKU строк страницы
     */
    public function sumFor(iterable $skus): string
    {
        $sum = '0.00';
        foreach ($skus as $sku) {
            $sum = bcadd($sum, $this->value($sku) ?? '0.00', 2);
        }

        return $sum;
    }
}
