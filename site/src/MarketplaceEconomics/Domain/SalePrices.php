<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Domain;

use App\MarketplaceOperations\Application\DTO\OperationRecord;
use App\MarketplaceOperations\Enum\OperationKind;

/**
 * Продажи листинга за день, сгруппированные по цене продавца за штуку. Операция с той же ссылкой на источник, что у
 * продажи (СПП, комиссия, логистика отправления), относится к её цене; общая у нескольких цен — делится по штукам;
 * со ссылкой возврата или продажи без количества — ни к одной цене не относится; без таких ссылок — ничья
 * ({@see self::unlinked()}).
 */
final class SalePrices
{
    /** @var array<int, int> цена, копейки => продано штук */
    private array $units = [];
    /** @var array<string, array<int, int>> вид => цена => сумма */
    private array $linked = [];
    /** @var array<string, int> вид => сумма операций без продажи */
    private array $unlinked = [];

    /** @param list<OperationRecord> $operations операции одного листинга за день */
    public function __construct(array $operations)
    {
        $refUnits = $otherRefs = [];
        foreach ($operations as $op) {
            $units = abs($op->quantity ?? 0);
            if (OperationKind::RETURN === $op->kind || (OperationKind::SALE === $op->kind && 0 === $units)) {
                $otherRefs += array_fill_keys($op->sourceRefs, true);
            }
            if (OperationKind::SALE !== $op->kind || 0 === $units) {
                continue;
            }
            $price = DayEconomicsCalculator::part($op->amountMinor, 1, $units);
            $this->units[$price] = ($this->units[$price] ?? 0) + $units;
            $this->link($op->kind, $price, $op->amountMinor);
            foreach (array_unique($op->sourceRefs) as $ref) {
                $refUnits[$ref][$price] = ($refUnits[$ref][$price] ?? 0) + $units;
            }
        }
        foreach ($operations as $op) {
            // продажа без количества цены за штуку не имеет: ни к одной цене не относится
            if (OperationKind::SALE === $op->kind) {
                continue;
            }
            $weights = [];
            foreach (array_unique($op->sourceRefs) as $ref) {
                foreach ($refUnits[$ref] ?? [] as $price => $units) {
                    $weights[$price] = ($weights[$price] ?? 0) + $units;
                }
            }
            if ([] === $weights) {
                if ([] !== array_intersect_key($otherRefs, array_fill_keys($op->sourceRefs, true))) {
                    continue;
                }
                $this->unlinked[$op->kind->value] = ($this->unlinked[$op->kind->value] ?? 0) + $op->amountMinor;
                continue;
            }
            ksort($weights);
            $total = array_sum($weights);
            $before = 0;
            foreach ($weights as $price => $units) {
                $this->link($op->kind, $price, DayEconomicsCalculator::partAfter($op->amountMinor, $before, $units, $total));
                $before += $units;
            }
        }
        ksort($this->units);
    }

    /** @return array<int, int> цена за штуку, копейки => продано штук, по возрастанию цены */
    public function units(): array
    {
        return $this->units;
    }

    public function linked(OperationKind $kind, int $price): int
    {
        return $this->linked[$kind->value][$price] ?? 0;
    }

    public function unlinked(OperationKind $kind): int
    {
        return $this->unlinked[$kind->value] ?? 0;
    }

    /** Сколько покупатель заплатил за штуку: цена продавца без СПП и соинвестирования, копейки. */
    public function buyerPrice(int $price): int
    {
        $units = $this->units[$price] ?? 0;
        if (0 === $units) {
            return 0;
        }
        $paid = $this->linked(OperationKind::SALE, $price);
        foreach ([OperationKind::SPP, OperationKind::COINVESTMENT] as $discount) {
            // скидка без ссылки — по штукам, как в расчёте дня
            $paid -= $this->linked($discount, $price) + DayEconomicsCalculator::part($this->unlinked($discount), $units, array_sum($this->units));
        }

        return DayEconomicsCalculator::part($paid, 1, $units);
    }

    private function link(OperationKind $kind, int $price, int $amount): void
    {
        $this->linked[$kind->value][$price] = ($this->linked[$kind->value][$price] ?? 0) + $amount;
    }
}
