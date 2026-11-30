<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Infrastructure\Export;

use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactReport;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFactRow;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageFilter;
use App\MarketplaceSalesPlan\Domain\PlanFactCell;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Выгрузка «РнП» — те же строки и итог, что на экране. Тексты — текстовыми ячейками, количество, рубли и
 * проценты — числами; план 0 — пустой процент.
 */
final readonly class SalesPlanFactXlsxExporter
{
    public const array FIGURE_HEADERS = [
        'Продажи план, шт', 'Продажи факт, шт', 'Отклонение, шт', 'Выполнение по шт, %',
        'Продажи план, ₽', 'Продажи факт, ₽', 'Отклонение, ₽', 'Выполнение по ₽, %',
        'Средний чек план, ₽', 'Средний чек факт, ₽',
        'Валовая прибыль план, ₽', 'Валовая прибыль факт, ₽', 'Отклонение ВП, ₽',
        'Ozon заказано, шт', 'Ozon в пути, шт', 'Ozon отменено, шт',
    ];

    public function write(SalesPlanFactReport $report, string $view, string $outputPath): void
    {
        $listings = 'listings' === $view;
        $writer = new Writer();
        $writer->openToFile($outputPath);
        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName('РнП');
            $sheet->setSheetView((new SheetView())->setFreezeRow(2));
            $head = $listings ? ['Маркетплейс', 'Артикул продавца', 'SKU', 'Размер', 'Товар', 'Пометка'] : ['Период', 'Пометка'];
            $writer->addRow(new Row(array_map(self::text(...), [...$head, ...self::FIGURE_HEADERS]), (new Style())->setFontBold()));
            foreach ($report->rows as $row) {
                $texts = $listings
                    ? [SalesPlanPageFilter::CHANNELS[$row->channel ?? ''] ?? '', $row->supplierSku ?? '', $row->sku ?? '', $row->size ?? '', $row->label, self::marks($row)]
                    : [$row->label, self::marks($row)];
                $writer->addRow(new Row([...array_map(self::text(...), $texts), ...self::figures($row->cell)]));
            }
            $total = array_fill(0, \count($head), '');
            $total[$listings ? 4 : 0] = 'Итого';
            if ($report->withoutCost) {
                $total[$listings ? 5 : 1] = 'нет себестоимости';
            }
            $writer->addRow(new Row([...array_map(self::text(...), $total), ...self::figures($report->total)], (new Style())->setFontBold()));
        } finally {
            $writer->close();
        }
    }

    private static function marks(SalesPlanFactRow $row): string
    {
        return implode(', ', array_keys(array_filter([
            'вне плана' => $row->outOfPlan,
            'нет себестоимости' => $row->withoutCost,
            'факт неполный' => $row->beforeFact,
            'дозревает' => $row->maturing,
        ])));
    }

    /**
     * @return list<Cell>
     */
    private static function figures(PlanFactCell $cell): array
    {
        return [
            new NumericCell($cell->plan->qty, null),
            new NumericCell($cell->fact->qty, null),
            new NumericCell($cell->qtyDeviation(), null),
            self::percent($cell->qtyCompletion()),
            self::rubles($cell->plan->amountMinor),
            self::rubles($cell->fact->amountMinor),
            self::rubles($cell->amountDeviation()),
            self::percent($cell->amountCompletion()),
            self::rubles($cell->plan->averageCheckMinor()),
            self::rubles($cell->fact->averageCheckMinor()),
            self::rubles($cell->plan->grossProfitMinor()),
            self::rubles($cell->fact->grossProfitMinor()),
            self::rubles($cell->grossProfitDeviation()),
            self::count($cell->orderedQty),
            self::count($cell->inTransitQty),
            self::count($cell->cancelledQty),
        ];
    }

    private static function text(string $value): StringCell
    {
        return new StringCell($value, null);
    }

    private static function rubles(?int $minor): Cell
    {
        return null === $minor ? new EmptyCell(null, null) : new NumericCell(0 === $minor % 100 ? intdiv($minor, 100) : $minor / 100, null);
    }

    private static function percent(?string $value): Cell
    {
        return null === $value ? new EmptyCell(null, null) : new NumericCell((float) $value, null);
    }

    private static function count(?int $value): Cell
    {
        return null === $value ? new EmptyCell(null, null) : new NumericCell($value, null);
    }
}
