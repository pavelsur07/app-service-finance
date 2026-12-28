<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Export;

use App\MarketplaceEconomics\Application\DTO\EconomicsDynamicsReport;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsGroup;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsReport;
use App\MarketplaceEconomics\Domain\SkuMetrics;
use App\Shared\Domain\ValueObject\Money;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/** Отчёт R1 в xlsx: те же строки и итоги, что на экране; суммы — рубли числом. */
final readonly class SkuEconomicsXlsxExporter
{
    /** @param bool $selfBuyouts управленческий вид: колонки самовыкупов; «как в отчёте МП» — без них */
    public function response(SkuEconomicsReport $report, bool $allocated, bool $selfBuyouts = true): BinaryFileResponse
    {
        $path = $this->writeFile($report, $allocated, $selfBuyouts);
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('economics-sku-%s-%s.xlsx', $report->from->format('Ymd'), $report->to->format('Ymd')));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->deleteFileAfterSend();

        return $response;
    }

    /** Временный xlsx-файл отчёта; удаляет вызывающий. */
    public function writeFile(SkuEconomicsReport $report, bool $allocated, bool $selfBuyouts = true): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'me-sku-');
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $title = new Row([Cell::fromValue(sprintf('Экономика SKU · %s – %s', $report->from->format('d.m.Y'), $report->to->format('d.m.Y')))]);
            if ([] !== $report->stockNotes) {
                $title->addCell(new StringCell(implode(' ', $report->stockNotes), null));
            }
            $writer->addRow($title);
            // По категориям — первая колонка «Категория», листинги по группам; групповых подытогов нет,
            // чтобы сумма столбца в Excel не задваивалась. По тегам — плоский список: листинг с несколькими
            // тегами иначе повторился бы, теги — в колонке «Теги».
            $byCategory = 'category' === $report->groupBy && null !== $report->groups;
            $lead = $byCategory ? ['Категория'] : [];
            $abcHeaders = $allocated ? ['ABC оборот', 'ABC СМ3'] : ['ABC оборот'];
            $emptyLabels = array_fill(0, \count($lead) + \count($abcHeaders) + 5, '');
            $extra = ['Возвраты, ₽', 'Остаток, шт.', 'Остаток, ₽', 'Реклама, ₽', 'Реклама, %', 'Подписки, ₽', 'Подписки, %', 'Прочее продвижение, ₽', 'Прочее продвижение, %',
                'Затраты МП, ₽', 'Статьи затрат МП, ₽', 'Комиссия/ед., ₽', 'СМ1/ед., ₽', 'СМ2/ед., ₽'];
            if ($allocated) {
                array_push($extra, 'СМ3/ед., ₽', 'ROI, %');
            }
            $writer->addRow(Row::fromValues([...$lead, 'SKU', 'Название', ...$abcHeaders, 'Канал', 'Категория', 'Теги', 'Артикул', ...self::metricHeaders($allocated, 'Всего продвижение, ₽', withShares: true), ...$extra, ...self::costPriceHeaders($selfBuyouts, withShares: true), 'Себест./ед., ₽', 'Логист./ед., ₽', 'CAC/ед., ₽', 'Ср. чек, ₽',
                ...($selfBuyouts ? ['Самовыкупы, шт.', 'Самовыкупы, ₽', 'Самовыкуп/ед., ₽', 'Доля самовыкупов, %', 'Возврат товара выкупом, ₽'] : [])]));
            $sections = $byCategory
                ? array_map(static fn (SkuEconomicsGroup $g): array => [[$g->name], $g->rows], $report->groups)
                : [[[], $report->rows]];
            foreach ($sections as [$prefix, $rows]) {
                foreach ($rows as $row) {
                    $classes = [$row->abcRevenue->value];
                    if ($allocated) {
                        $classes[] = $row->abcProfit->value ?? '';
                    }
                    $writer->addRow($this->skuRow([...$prefix, $row->sku, (string) $row->title, ...$classes, SkuEconomicsFilter::CHANNELS[(string) $row->channel] ?? '', (string) $row->category, implode(', ', $row->tags), (string) $row->supplierSku], $row->current, $allocated, $selfBuyouts));
                }
            }
            if (null !== $report->unallocated) {
                $writer->addRow($this->skuRow(['Нераспределено', ...$emptyLabels], $report->unallocated, $allocated, $selfBuyouts));
            }
            $writer->addRow($this->skuRow(['Итого', ...$emptyLabels], $report->total, $allocated, $selfBuyouts));
        } finally {
            $writer->close();
        }

        return $path;
    }

    /** @param bool $selfBuyouts управленческий вид: колонки самовыкупов после метрик */
    public function dynamicsResponse(EconomicsDynamicsReport $report, bool $allocated, bool $selfBuyouts = true): BinaryFileResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'me-dyn-');
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $writer->addRow(new Row([Cell::fromValue(sprintf('Динамика · %s – %s', $report->from->format('d.m.Y'), $report->to->format('d.m.Y')))]));
            $headers = ['С', 'По', ...self::metricHeaders($allocated, 'Всего продвижение'), ...($selfBuyouts ? ['Самовыкупы, шт.', 'Самовыкупы', 'Возврат товара выкупом'] : []), ...self::costPriceHeaders($selfBuyouts)];
            $writer->addRow(new Row(array_map(static fn (string $h): Cell => Cell::fromValue($h), $headers)));
            foreach ($report->steps as $step) {
                $writer->addRow($this->dynamicsRow([$step['from']->format('d.m.Y'), $step['to']->format('d.m.Y')], $step['metrics'], $allocated, $selfBuyouts));
            }
            $writer->addRow($this->dynamicsRow(['Итого', ''], $report->total, $allocated, $selfBuyouts));
        } finally {
            $writer->close();
        }

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('economics-dynamics-%s-%s.xlsx', $report->from->format('Ymd'), $report->to->format('Ymd')));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->deleteFileAfterSend();

        return $response;
    }

    /** @return list<string> */
    private static function metricHeaders(bool $allocated, string $adsLabel, bool $withShares = false): array
    {
        $columns = ['Продано, шт.', 'Возвраты, шт.', 'Выручка', 'Выручка с СПП', 'НДС к уплате', 'Выручка без НДС', 'Себестоимость', 'Выручка без НДС − себестоимость'];
        foreach (['Комиссия', 'Логистика туда', 'Логистика обратно', 'Эквайринг', 'Прочие СМ1'] as $label) {
            $columns[] = $label;
            if ($withShares) {
                $columns[] = $label.', %';
            }
        }
        array_push($columns, 'СМ1', 'СМ1, %', $adsLabel, 'ДРР, %', 'СМ2', 'СМ2, %');

        return $allocated ? [...$columns, 'Склад и прочие МП', 'СМ3', 'СМ3, %', 'СПП (справочно)'] : [...$columns, 'СПП (справочно)'];
    }

    /** @param list<string> $label первые колонки строки */
    private function dynamicsRow(array $label, SkuMetrics $metrics, bool $allocated, bool $selfBuyouts): Row
    {
        $row = $this->row($label, $metrics, $allocated);
        if ($selfBuyouts) {
            $row->addCell(Cell::fromValue($metrics->selfBuyoutQty));
            $row->addCell(Cell::fromValue($metrics->selfBuyout / 100));
            $row->addCell(Cell::fromValue($metrics->goodsReturn / 100));
        }
        $this->addCostPrice($row, $metrics, $selfBuyouts);

        return $row;
    }

    /** @return list<string> из чего сложилась «Себестоимость»: в сумме денежные колонки дают её */
    private static function costPriceHeaders(bool $selfBuyouts, bool $withShares = false): array
    {
        return ['Себестоимость продаж, ₽', ...($withShares ? ['Себес. %'] : []), 'Возврат себестоимости: возвраты, ₽', ...($withShares ? ['Возврат себестоимости: возвраты, %'] : []), ...($selfBuyouts ? ['Возврат себестоимости: самовыкупы, ₽'] : [])];
    }

    private static function shareCell(?float $value): Cell
    {
        return Cell::fromValue($value ?? '—', (new Style())->setFormat('0.00'));
    }

    private function addCostPrice(Row $row, SkuMetrics $metrics, bool $selfBuyouts, bool $withShares = false): void
    {
        $row->addCell(Cell::fromValue($metrics->costPriceSold() / 100));
        if ($withShares) {
            $row->addCell(self::shareCell($metrics->costPriceSoldPct()));
        }
        $row->addCell(Cell::fromValue($metrics->costPriceReturns / 100));
        if ($withShares) {
            $row->addCell(self::shareCell($metrics->costPriceReturnsPct()));
        }
        if ($selfBuyouts) {
            $row->addCell(Cell::fromValue($metrics->costPriceSelfBuyout / 100));
        }
    }

    /** @param list<string> $label первые колонки строки */
    private function skuRow(array $label, SkuMetrics $metrics, bool $allocated, bool $selfBuyouts): Row
    {
        $row = $this->row($label, $metrics, $allocated, withShares: true);
        $row->addCell(Cell::fromValue($metrics->returnsAmount / 100));
        $row->addCell(Cell::fromValue($metrics->stockQty()));
        $details = [];
        foreach ($metrics->costDetails() as $measure => $amount) {
            $details[] = SkuMetrics::costLabel($measure).' '.Money::fromMinor($amount, 'RUB')->toDecimalString();
        }
        $stock = $metrics->stockValue();
        $row->addCell(Cell::fromValue(null === $stock ? null : $stock / 100));
        foreach ([$metrics->advertising, $metrics->subscriptions, $metrics->otherPromotion()] as $minor) {
            $row->addCell(Cell::fromValue($minor / 100));
            $row->addCell(self::shareCell($metrics->expensePct($minor)));
        }
        $row->addCell(Cell::fromValue($metrics->totalCosts() / 100));
        $row->addCell(new StringCell(implode("\n", $details), null));
        foreach ([$metrics->commissionPerUnit(), $metrics->md1PerUnit(), $metrics->md2PerUnit()] as $minor) {
            $row->addCell(Cell::fromValue(null === $minor ? null : $minor / 100));
        }
        if ($allocated) {
            $full = $metrics->fullPerUnit();
            $row->addCell(Cell::fromValue(null === $full ? null : $full / 100));
            $row->addCell(Cell::fromValue($metrics->roi()));
        }
        $this->addCostPrice($row, $metrics, $selfBuyouts, withShares: true);
        foreach ([$metrics->costPricePerUnit(), $metrics->logisticsPerUnit(), $metrics->cacPerUnit(), $metrics->averageCheck()] as $minor) {
            $row->addCell(Cell::fromValue(null === $minor ? null : $minor / 100));
        }
        if ($selfBuyouts) {
            $perUnit = $metrics->selfBuyoutPerUnit();
            $row->addCell(Cell::fromValue($metrics->selfBuyoutQty));
            $row->addCell(Cell::fromValue($metrics->selfBuyout / 100));
            $row->addCell(Cell::fromValue(null === $perUnit ? null : $perUnit / 100));
            $row->addCell(Cell::fromValue($metrics->selfBuyoutShare()));
            $row->addCell(Cell::fromValue($metrics->goodsReturn / 100));
        }

        return $row;
    }

    /** @param list<string> $label первые колонки строки */
    private function row(array $label, SkuMetrics $m, bool $allocated, bool $withShares = false): Row
    {
        $rub = static fn (int $minor): float => $minor / 100;
        $values = [...$label, $m->salesQty, $m->returnsQty, $rub($m->revenue), $rub($m->revenueWithSpp()), $rub($m->vat), $rub($m->revenueNet()), $rub($m->costPrice), $rub($m->gross())];
        foreach ([$m->commission, $m->logisticsTo, $m->logisticsBack, $m->acquiring, $m->otherMd1] as $minor) {
            $values[] = $rub($minor);
            if ($withShares) {
                $values[] = self::shareCell($m->expensePct($minor));
            }
        }
        $values = [...$values, $rub($m->md1()), $m->percentOfRevenue($m->md1()), $rub($m->ads), $m->drr(), $rub($m->md2()), $m->percentOfRevenue($m->md2())];
        $values = $allocated ? [...$values, $rub($m->overhead), $rub($m->full()), $m->percentOfRevenue($m->full()), $rub($m->spp)] : [...$values, $rub($m->spp)];

        return new Row(array_map(static fn (Cell|string|int|float|null $v): Cell => match (true) {
            $v instanceof Cell => $v,
            \is_string($v) => new StringCell($v, null),
            default => Cell::fromValue($v),
        }, $values));
    }
}
