<?php

declare(strict_types=1);

namespace App\MarketplaceEconomics\Infrastructure\Export;

use App\MarketplaceEconomics\Application\DTO\EconomicsDynamicsReport;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsFilter;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsGroup;
use App\MarketplaceEconomics\Application\DTO\SkuEconomicsReport;
use App\MarketplaceEconomics\Domain\SkuMetrics;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/** Отчёт R1 в xlsx: те же строки и итоги, что на экране; суммы — рубли числом. */
final readonly class SkuEconomicsXlsxExporter
{
    public function response(SkuEconomicsReport $report, bool $allocated): BinaryFileResponse
    {
        $path = $this->writeFile($report, $allocated);
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('economics-sku-%s-%s.xlsx', $report->from->format('Ymd'), $report->to->format('Ymd')));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->deleteFileAfterSend();

        return $response;
    }

    /** Временный xlsx-файл отчёта; удаляет вызывающий. */
    public function writeFile(SkuEconomicsReport $report, bool $allocated): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'me-sku-');
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $writer->addRow(new Row([Cell::fromValue(sprintf('Экономика SKU · %s – %s', $report->from->format('d.m.Y'), $report->to->format('d.m.Y')))]));
            // По категориям — первая колонка «Категория», листинги по группам; групповых подытогов нет,
            // чтобы сумма столбца в Excel не задваивалась. По тегам — плоский список: листинг с несколькими
            // тегами иначе повторился бы, теги — в колонке «Теги».
            $byCategory = 'category' === $report->groupBy && null !== $report->groups;
            $lead = $byCategory ? ['Категория'] : [];
            $abcHeaders = $allocated ? ['ABC оборот', 'ABC СМ3'] : ['ABC оборот'];
            $emptyLabels = array_fill(0, \count($lead) + \count($abcHeaders) + 4, '');
            $writer->addRow(Row::fromValues([...$lead, 'SKU', 'Название', ...$abcHeaders, 'Канал', 'Категория', 'Теги', ...self::metricHeaders($allocated), 'Себест./ед., ₽', 'Логист./ед., ₽', 'CAC/ед., ₽', 'Ср. чек, ₽']));
            $sections = $byCategory
                ? array_map(static fn (SkuEconomicsGroup $g): array => [[$g->name], $g->rows], $report->groups)
                : [[[], $report->rows]];
            foreach ($sections as [$prefix, $rows]) {
                foreach ($rows as $row) {
                    $classes = [$row->abcRevenue->value];
                    if ($allocated) {
                        $classes[] = $row->abcProfit->value ?? '';
                    }
                    $writer->addRow($this->skuRow([...$prefix, $row->sku, (string) $row->title, ...$classes, SkuEconomicsFilter::CHANNELS[(string) $row->channel] ?? '', (string) $row->category, implode(', ', $row->tags)], $row->current, $allocated));
                }
            }
            if (null !== $report->unallocated) {
                $writer->addRow($this->skuRow(['Нераспределено', ...$emptyLabels], $report->unallocated, $allocated));
            }
            $writer->addRow($this->skuRow(['Итого', ...$emptyLabels], $report->total, $allocated));
        } finally {
            $writer->close();
        }

        return $path;
    }

    public function dynamicsResponse(EconomicsDynamicsReport $report, bool $allocated): BinaryFileResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'me-dyn-');
        $writer = new Writer();
        $writer->openToFile($path);
        try {
            $writer->addRow(new Row([Cell::fromValue(sprintf('Динамика · %s – %s', $report->from->format('d.m.Y'), $report->to->format('d.m.Y')))]));
            $writer->addRow(new Row(array_map(static fn (string $h): Cell => Cell::fromValue($h), ['С', 'По', ...self::metricHeaders($allocated)])));
            foreach ($report->steps as $step) {
                $writer->addRow($this->row([$step['from']->format('d.m.Y'), $step['to']->format('d.m.Y')], $step['metrics'], $allocated));
            }
            $writer->addRow($this->row(['Итого', ''], $report->total, $allocated));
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
    private static function metricHeaders(bool $allocated): array
    {
        $columns = ['Продано, шт.', 'Возвраты, шт.', 'Выручка', 'Выручка с СПП', 'НДС к уплате', 'Выручка без НДС', 'Себестоимость', 'Выручка без НДС − себестоимость',
            'Комиссия', 'Логистика туда', 'Логистика обратно', 'Эквайринг', 'Прочие СМ1', 'СМ1', 'СМ1, %', 'Реклама', 'ДРР, %', 'СМ2', 'СМ2, %'];

        return $allocated ? [...$columns, 'Склад и прочие МП', 'СМ3', 'СМ3, %', 'СПП (справочно)'] : [...$columns, 'СПП (справочно)'];
    }

    /** @param list<string> $label первые колонки строки */
    private function skuRow(array $label, SkuMetrics $metrics, bool $allocated): Row
    {
        $row = $this->row($label, $metrics, $allocated);
        foreach ([$metrics->costPricePerUnit(), $metrics->logisticsPerUnit(), $metrics->cacPerUnit(), $metrics->averageCheck()] as $minor) {
            $row->addCell(Cell::fromValue(null === $minor ? null : $minor / 100));
        }

        return $row;
    }

    /** @param list<string> $label первые колонки строки */
    private function row(array $label, SkuMetrics $m, bool $allocated): Row
    {
        $rub = static fn (int $minor): float => $minor / 100;
        $values = [...$label, $m->salesQty, $m->returnsQty, $rub($m->revenue), $rub($m->revenueWithSpp()), $rub($m->vat), $rub($m->revenueNet()), $rub($m->costPrice), $rub($m->gross()), $rub($m->commission),
            $rub($m->logisticsTo), $rub($m->logisticsBack), $rub($m->acquiring), $rub($m->otherMd1), $rub($m->md1()), $m->percentOfRevenue($m->md1()), $rub($m->ads), $m->drr(), $rub($m->md2()), $m->percentOfRevenue($m->md2())];
        $values = $allocated ? [...$values, $rub($m->overhead), $rub($m->full()), $m->percentOfRevenue($m->full()), $rub($m->spp)] : [...$values, $rub($m->spp)];

        return new Row(array_map(static fn (string|int|float|null $v): Cell => Cell::fromValue($v), $values));
    }
}
