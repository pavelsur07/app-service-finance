<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Export;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

final class XlsxMoney
{
    private const EXCEL_SIGNIFICANT_DIGITS = 15;
    private const FORMAT_MONEY = '#,##0.00';

    public static function money(Cell $cell, string $amount): void
    {
        $digits = trim(str_replace(['-', '.'], '', $amount), '0');
        $number = (float) $amount;
        if (\strlen($digits) <= self::EXCEL_SIGNIFICANT_DIGITS && 0 === bccomp($amount, sprintf('%.2F', (float) (string) $number), 2)) {
            $cell->setValueExplicit($number, DataType::TYPE_NUMERIC);
            $cell->getStyle()->getNumberFormat()->setFormatCode(self::FORMAT_MONEY);
        } else {
            $cell->setValueExplicit($amount, DataType::TYPE_STRING);
        }
    }
}
