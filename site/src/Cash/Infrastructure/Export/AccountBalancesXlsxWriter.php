<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Export;

use App\Cash\Api\Response\AccountBalancesResponse;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final readonly class AccountBalancesXlsxWriter
{
    public function write(AccountBalancesResponse $response, string $path): void
    {
        $report = $response->toArray();
        $book = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $precision = ini_set('precision', '15');
        try {
            $sheet->fromArray([['Остатки и счета', $report['period']['from'], $report['period']['to']],
                ['Валюта', 'Счёт', 'Тип', 'На начало', 'Поступило', 'Списано', 'На конец', 'Изменение', 'Переводы на счёт', 'Переводы со счёта', 'Расхождение', 'Причина']]);
            $sheet->freezePane('D3');
            $sheet->getStyle('A1:L2')->getFont()->setBold(true);
            foreach (range('A', 'L') as $column) {
                $sheet->getColumnDimension($column)->setWidth(in_array($column, ['B', 'L'], true) ? 38 : 22);
            }
            $i = 3;
            foreach ($report['currencies'] as $group) {
                foreach ([...$group['accounts'], ['name' => 'Итого без внутренних переводов', 'type_label' => '', ...$group['total']]] as $a) {
                    foreach ([$group['currency'], $a['name'], $a['type_label']] as $j => $text) {
                        $sheet->getCell([$j + 1, $i])->setValueExplicit($text, DataType::TYPE_STRING);
                    }
                    foreach ([$a['opening'], $a['inflow'], $a['outflow'], $a['closing'], $a['change'], $a['transfer_inflow'], $a['transfer_outflow'], $a['difference'] ?? $a['gap']['amount'] ?? null] as $j => $value) {
                        if (null !== $value) {
                            XlsxMoney::money($sheet->getCell([$j + 4, $i]), $value);
                        }
                    }
                    $sheet->setCellValue('L'.$i, match ($a['gap']['reason'] ?? null) {
                        'initial_balance' => 'Начальный остаток внутри периода',
                        'before_opening' => 'Операции до начального остатка',
                        'mismatch' => 'Не сходится с операциями',
                        default => '',
                    });
                    ++$i;
                }
                $sheet->getStyle('A'.($i - 1).':L'.($i - 1))->getFont()->setBold(true);
            }
            (new Xlsx($book))->save($path);
        } finally {
            if (false !== $precision) {
                ini_set('precision', $precision);
            }
            $book->disconnectWorksheets();
        }
    }
}
