<?php

declare(strict_types=1);

namespace App\Finance\Engine;

use App\Finance\Enum\PLValueFormat;

final class ValueFormatter
{
    /** Сравниваем видимые значения отчёта, в том числе проценты в п. п. */
    public function difference(float $before, float $after, PLValueFormat $format): string
    {
        $percent = PLValueFormat::PERCENT === $format;
        $digits = match ($format) {
            PLValueFormat::PERCENT => 1,
            PLValueFormat::RATIO => 4,
            default => 2,
        };
        $scale = $percent ? 100 : 1;
        $delta = round($after * $scale, $digits) - round($before * $scale, $digits);

        return number_format($delta, $digits, '.', ' ').($percent ? ' п. п.' : '');
    }

    public function format(float $value, PLValueFormat $format): string
    {
        return match ($format) {
            PLValueFormat::MONEY => number_format($value, 2, '.', ' '),
            PLValueFormat::PERCENT => number_format($value * 100.0, 1, '.', ' ').' %',
            PLValueFormat::RATIO => number_format($value, 4, '.', ' '),
            PLValueFormat::QTY => number_format($value, 2, '.', ' '),
        };
    }
}
