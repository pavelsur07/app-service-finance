<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Domain;

use Webmozart\Assert\Assert;

/**
 * Ячейка плана «листинг × день» для записи: продажи, шт; сумма продаж до СПП и себестоимость продаж
 * в копейках. Количество 0 — удалить план дня. День — день заказа.
 */
final readonly class SalesPlanCell
{
    // Ячейка — до 10^14 копеек: сумма отчёта упрётся в int64 только на ~90 тыс. ячеек у верхних пределов.
    public const int MAX_QTY = 100_000;
    public const int MAX_UNIT_PRICE_MINOR = 1_000_000_000; // 10 млн ₽ за единицу

    public string $listingId;

    public function __construct(
        string $listingId,
        public string $date,
        public int $salesQty,
        public int $salesAmountMinor,
        public int $costAmountMinor,
    ) {
        Assert::uuid($listingId);
        Assert::regex($date, '/^\d{4}-\d{2}-\d{2}$/');
        [$year, $month, $day] = array_map(intval(...), explode('-', $date));
        Assert::true(checkdate($month, $day, $year), sprintf('Нет такого дня: %s.', $date));
        Assert::range($salesQty, 0, self::MAX_QTY);
        Assert::greaterThanEq($salesAmountMinor, 0);
        Assert::greaterThanEq($costAmountMinor, 0);
        $this->listingId = strtolower($listingId);
    }

    public static function fromUnitPrices(string $listingId, string $date, int $qty, int $checkMinor, int $unitCostMinor): self
    {
        Assert::range($checkMinor, 0, self::MAX_UNIT_PRICE_MINOR);
        Assert::range($unitCostMinor, 0, self::MAX_UNIT_PRICE_MINOR);

        return new self($listingId, $date, $qty, $qty * $checkMinor, $qty * $unitCostMinor);
    }

    public function isDeletion(): bool
    {
        return 0 === $this->salesQty;
    }

    public function key(): string
    {
        return $this->date.'|'.$this->listingId;
    }
}
