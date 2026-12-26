<?php

declare(strict_types=1);

namespace App\Deals\Service;

use App\Deals\Entity\DealItem;
use App\Deals\Exception\ValidationFailed;
use App\Shared\Domain\ValueObject\Money;

/**
 * @phpstan-type Line array{qty:string,gross:string,vat:string,planned:?string}
 */
final class SaleLines
{
    /**
     * @param iterable<DealItem> $items
     * @param list<array<string,Line>> $posted
     * @param array<string,string> $quantities
     * @param array<string,string> $amounts
     *
     * @return array<string,Line>
     */
    public static function split(iterable $items, array $posted, array $quantities, array $amounts): array
    {
        if ([] !== array_intersect_key($quantities, $amounts)) {
            throw new ValidationFailed('По позиции укажите либо количество, либо сумму с НДС.');
        }
        $lines = [];
        foreach ($items as $item) {
            $id = (string) $item->getId();
            if (!isset($quantities[$id]) && !isset($amounts[$id])) {
                continue;
            }
            $leftQty = $item->getQty();
            $leftGross = $item->getAmount();
            $leftVat = $item->getVatAmount() ?? throw new ValidationFailed('Заполните условия НДС по позиции.');
            $leftPlan = $item->getPlannedCost();
            foreach ($posted as $sale) {
                if (!isset($sale[$id])) {
                    continue;
                }
                $line = $sale[$id];
                $leftQty = bcsub($leftQty, $line['qty'], 12);
                $leftGross = bcsub($leftGross, $line['gross'], 2);
                $leftVat = bcsub($leftVat, $line['vat'], 2);
                if (null !== $leftPlan) {
                    $leftPlan = bcsub($leftPlan, $line['planned'] ?? '0', 2);
                }
            }
            $byQty = isset($quantities[$id]);
            $value = $quantities[$id] ?? $amounts[$id];
            if (!preg_match('/^\d{1,13}(\.\d{1,2})?$/D', $value) || bccomp($value, '0', 2) <= 0 || bccomp($value, $byQty ? $leftQty : $leftGross, 12) > 0) {
                throw new ValidationFailed('Проверьте остаток по позиции «'.$item->getName().'».');
            }
            $final = 0 === bccomp($value, $byQty ? $leftQty : $leftGross, 12);
            if ($final) {
                $qty = bcadd($leftQty, '0', 12);
                $gross = bcadd($leftGross, '0', 2);
                $vat = bcadd($leftVat, '0', 2);
                $planned = $leftPlan;
            } else {
                // Доля услуги при вводе суммы может быть меньше сотой. Последняя часть забирает точный остаток.
                $qty = $byQty ? bcadd($value, '0', 12) : bcdiv(bcmul($leftQty, $value, 14), $leftGross, 12);
                $gross = $byQty ? self::share($leftGross, $qty, $leftQty) : bcadd($value, '0', 2);
                $vat = self::share($leftVat, $gross, $leftGross);
                $planned = null === $leftPlan ? null : self::share($leftPlan, $gross, $leftGross);
                if (bccomp($qty, '0', 12) <= 0 || bccomp($gross, $leftGross, 2) >= 0 || bccomp(bcsub($leftGross, $gross, 2), bcsub($leftVat, $vat, 2), 2) <= 0) {
                    throw new ValidationFailed('Уточните сумму позиции с учётом округления до копейки.');
                }
            }
            if (bccomp($gross, $vat, 2) <= 0) {
                throw new ValidationFailed('Сумма без НДС должна быть положительной.');
            }
            $lines[$id] = compact('qty', 'gross', 'vat', 'planned');
        }
        if ([] === $lines || count($lines) !== count($quantities) + count($amounts)) {
            throw new ValidationFailed('Выберите позиции этой сделки.');
        }

        return $lines;
    }

    private static function share(string $total, string $part, string $base): string
    {
        return Money::fromString($total, 'RUB')->multiplyByRatio($part, $base)->toDecimalString();
    }
}
