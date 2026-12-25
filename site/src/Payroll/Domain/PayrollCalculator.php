<?php

declare(strict_types=1);

namespace App\Payroll\Domain;

use App\Shared\Domain\ValueObject\Money;

/**
 * @phpstan-type Line array{category:string,center:string,fixed:string,bonus:string,shares:array<string,string>,bonuses:array<string,string>}
 * @phpstan-type Operation array{category:string,center:string,project:string,kind:string,amount:string}
 */
final readonly class PayrollCalculator
{
    /**
     * @param list<Line> $lines
     *
     * @return array{total:string, fixed:string, bonus:string, operations:list<Operation>}
     */
    public function calculate(array $lines): array
    {
        $zero = Money::fromMinor(0, 'RUB');
        $totals = ['fixed' => $zero, 'bonus' => $zero];
        $operations = [];
        foreach ($lines as $line) {
            $fixed = self::amount($line['fixed']);
            $bonus = self::amount($line['bonus']);
            $parts = [
                'fixed' => $this->split($fixed, $line['shares']),
                'bonus' => [] === $line['bonuses'] ? $this->split($bonus, $line['shares']) : array_map(self::amount(...), $line['bonuses']),
            ];
            $sum = $zero;
            foreach ($parts['bonus'] as $part) {
                $sum = $sum->add($part);
            }
            if (!$sum->equals($bonus)) {
                throw new \DomainException('Суммы по проектам должны совпадать с премией.');
            }
            foreach ($parts as $kind => $projects) {
                foreach ($projects as $project => $part) {
                    if ($part->isZero()) {
                        continue;
                    }
                    $totals[$kind] = $totals[$kind]->add($part);
                    $key = implode(':', [$line['category'], $line['center'], $project, $kind]);
                    $operations[$key] ??= ['category' => $line['category'], 'center' => $line['center'], 'project' => $project, 'kind' => $kind, 'amount' => '0.00'];
                    $operations[$key]['amount'] = bcadd($operations[$key]['amount'], $part->toDecimalString(), 2);
                }
            }
        }
        $total = $totals['fixed']->add($totals['bonus'])->toDecimalString();
        if (strlen($total) > 16) {
            throw new \DomainException('Сумма превышает допустимую для ОПиУ.');
        }

        return ['fixed' => $totals['fixed']->toDecimalString(), 'bonus' => $totals['bonus']->toDecimalString(), 'total' => $total, 'operations' => array_values($operations)];
    }

    private static function amount(string $value): Money
    {
        if (!preg_match('/^\d{1,13}(?:\.\d{1,2})?$/D', $value)) {
            throw new \DomainException('Введите неотрицательную сумму с точностью до копеек.');
        }

        return Money::fromString($value, 'RUB');
    }

    /**
     * Разность округлённых накопленных сумм исключает отрицательный остаток на последнем проекте.
     *
     * @param array<string,string> $shares
     *
     * @return array<string,Money>
     */
    private function split(Money $amount, array $shares): array
    {
        $percent = '0';
        $previous = Money::fromMinor(0, 'RUB');
        $parts = [];
        foreach ($shares as $project => $share) {
            if (!preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $share) || bccomp($share, '0', 2) <= 0) {
                throw new \DomainException('Доля проекта должна быть положительной, до двух знаков после запятой.');
            }
            $percent = bcadd($percent, $share, 2);
            if (bccomp($percent, '100', 2) > 0) {
                throw new \DomainException('Сумма долей превышает 100%.');
            }
            $current = $amount->percentage($percent);
            $parts[$project] = $current->subtract($previous);
            $previous = $current;
        }
        if ('100.00' !== $percent) {
            throw new \DomainException('Распределите ровно 100% фикса.');
        }

        return $parts;
    }
}
