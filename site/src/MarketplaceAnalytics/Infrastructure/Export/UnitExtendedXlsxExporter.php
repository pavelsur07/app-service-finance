<?php

declare(strict_types=1);

namespace App\MarketplaceAnalytics\Infrastructure\Export;

use App\MarketplaceAnalytics\Infrastructure\Query\UnitExtendedQuery;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

final readonly class UnitExtendedXlsxExporter
{
    private const FORMAT_MONEY = '#,##0.00 "₽"';
    private const FORMAT_PERCENT = '0.00"%"';
    private const FORMAT_INTEGER = '#,##0';
    private const FORMAT_NUMBER = '#,##0.###';

    private const HEADER_BG_COLOR = '2563EB';

    /**
     * Column definitions: [label, field, type].
     * Type: string|money|integer|percent.
     *
     * @var list<array{label: string, field: string, type: string}>
     */
    private const COLUMNS = [
        ['label' => 'SKU',             'field' => 'sku',            'type' => 'string'],
        ['label' => 'Наименование',    'field' => 'title',          'type' => 'string'],
        ['label' => 'Артикул',         'field' => 'sellerArticle',  'type' => 'string'],
        ['label' => 'Маркетплейс',     'field' => 'marketplace',    'type' => 'string'],
        ['label' => 'Теги',            'field' => 'tags',           'type' => 'tags'],
        ['label' => 'ABC выр.',        'field' => 'abcRevenue',     'type' => 'string'],
        ['label' => 'ABC приб.',       'field' => 'abcProfit',      'type' => 'string'],
        ['label' => 'Выручка',         'field' => 'revenue',        'type' => 'money'],
        ['label' => 'Кол-во',          'field' => 'quantity',       'type' => 'integer'],
        ['label' => 'Сред. чек',       'field' => 'averageCheckRub', 'type' => 'money'],
        ['label' => 'Возвраты',        'field' => 'returnsTotal',   'type' => 'money'],
        ['label' => 'Кол-во',          'field' => 'returnsQuantity', 'type' => 'integer'],
        ['label' => 'Выручка с СПП',   'field' => 'revenueWithSpp', 'type' => 'money'],
        ['label' => 'НДС',             'field' => 'vat',            'type' => 'money'],
        ['label' => 'Себестоимость',   'field' => 'costPriceTotal', 'type' => 'money'],
        ['label' => 'Себестоимость продаж', 'field' => 'costPriceSold', 'type' => 'money'],
        ['label' => 'Возврат себестоимости: возвраты', 'field' => 'costPriceReturns', 'type' => 'money'],
        ['label' => 'Себест. ед.',     'field' => 'costPriceUnit',  'type' => 'money'],
        ['label' => 'Ост. шт.',        'field' => 'stockQty',      'type' => 'number'],
        ['label' => 'Остаток на МП FBO/FBS/RFBS', 'field' => 'stockCapitalRub', 'type' => 'money'],
        ['label' => 'Комиссия',        'field' => 'commission',     'type' => 'money'],
        ['label' => 'Ком. сред.',      'field' => 'commissionAverageRub', 'type' => 'money'],
        ['label' => 'РР',              'field' => 'adSpend',        'type' => 'money'],
        ['label' => 'CAC,р',           'field' => 'cacRub',         'type' => 'money'],
        ['label' => 'ДРР(п) %',        'field' => 'drrPercent',     'type' => 'percent'],
        ['label' => 'Логистика',       'field' => 'logistics',      'type' => 'money'],
        ['label' => 'Прочие затраты',  'field' => 'otherCosts',     'type' => 'money'],
        ['label' => 'Итого затрат',    'field' => 'totalCosts',     'type' => 'money'],
        ['label' => 'Прибыль ед.',     'field' => 'profitUnit',     'type' => 'money'],
        ['label' => 'Прибыль',         'field' => 'profit',         'type' => 'money'],
        ['label' => 'Маржа %',         'field' => 'marginPercent',  'type' => 'percent'],
        ['label' => 'ROI %',           'field' => 'roiPercent',     'type' => 'percent'],
    ];

    private const BUYOUT_COLUMNS = [
        ['label' => 'Самовыкупы, шт.', 'field' => 'buyoutQty', 'type' => 'integer'],
        ['label' => 'Доля самовыкупов, %', 'field' => 'buyoutShare', 'type' => 'percent'],
        ['label' => 'Выручка самовыкупов', 'field' => 'buyoutRevenue', 'type' => 'money'],
        ['label' => 'Оплата за товар (справочно)', 'field' => 'buyoutPayment', 'type' => 'money'],
        ['label' => 'Возврат себестоимости: самовыкупы', 'field' => 'buyoutCostPrice', 'type' => 'money'],
        ['label' => 'Комиссия самовыкупов (справочно)', 'field' => 'buyoutCommission', 'type' => 'money'],
        ['label' => 'Логистика самовыкупов (справочно)', 'field' => 'buyoutLogistics', 'type' => 'money'],
        ['label' => 'Эквайринг самовыкупов (справочно)', 'field' => 'buyoutAcquiring', 'type' => 'money'],
        ['label' => 'НДС самовыкупов (справочно)', 'field' => 'buyoutVat', 'type' => 'money'],
        ['label' => 'Вознаграждение', 'field' => 'buyoutFee', 'type' => 'money'],
        ['label' => 'Потеря товара', 'field' => 'buyoutLoss', 'type' => 'money'],
        ['label' => 'Расходы на самовыкупы', 'field' => 'buyoutExpense', 'type' => 'money'],
        ['label' => 'В т. ч. возврат товара', 'field' => 'buyoutGoodsReturn', 'type' => 'money'],
        ['label' => 'Стоимость самовыкупа', 'field' => 'buyoutUnit', 'type' => 'money'],
        ['label' => 'Продвижение всего', 'field' => 'promotion', 'type' => 'money'],
        ['label' => 'ДРР общий, %', 'field' => 'promotionDrr', 'type' => 'percent'],
    ];

    /** @return list<array{label: string, field: string, type: string}> */
    private function columns(bool $selfBuyouts): array
    {
        return $selfBuyouts ? [...self::COLUMNS, ...self::BUYOUT_COLUMNS] : self::COLUMNS;
    }

    public function __construct(
        private UnitExtendedQuery $unitExtendedQuery,
    ) {
    }

    public function export(UnitExtendedExportRequest $request, string $outputPath): void
    {
        // Export should always contain full dataset; override the query's default UI limit.
        $result = $this->unitExtendedQuery->execute(
            $request->companyId,
            $request->marketplace,
            $request->periodFrom,
            $request->periodTo,
            \PHP_INT_MAX,
            tagIds: $request->tagIds,
            tagsMatchAll: $request->tagsMatchAll,
            selfBuyouts: $request->selfBuyouts,
        );

        $dataStyles = $this->buildDataStyles();
        $totalsStyles = $this->buildTotalsStyles();

        $writer = new Writer();
        $writer->openToFile($outputPath);

        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName('Unit-экономика');

            $writer->addRow($this->buildMetaRow($request, (int) ($result['totals']['sppMissingRows'] ?? 0), (int) ($result['totals']['vatMissingRows'] ?? 0)));
            $writer->addRow(new Row([]));
            $writer->addRow($this->buildHeaderRow($request->selfBuyouts));

            foreach ($result['items'] as $item) {
                $writer->addRow($this->buildDataRow($request->selfBuyouts, $item, $dataStyles));
            }

            if (null !== ($result['unallocated'] ?? null)) {
                $writer->addRow($this->buildTotalsRow($request->selfBuyouts, $result['unallocated'], $dataStyles, 'Не распределено по товарам'));
            }

            $writer->addRow($this->buildTotalsRow($request->selfBuyouts, $result['totals'], $totalsStyles, 'ИТОГО'));
        } finally {
            $writer->close();
        }
    }

    private function buildMetaRow(UnitExtendedExportRequest $request, int $sppMissingRows, int $vatMissingRows): Row
    {
        $marketplace = $request->marketplace ?? 'все';
        $generatedAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $text = sprintf(
            'Период: %s — %s | Маркетплейс: %s | Сформировано: %s',
            $request->periodFrom,
            $request->periodTo,
            $marketplace,
            $generatedAt,
        );

        if ($request->selfBuyouts) {
            $text .= ' | Управленческий · НДС и расходы МП сохранены. Расход самовыкупа = вознаграждение + потеря товара';
        }
        if ($sppMissingRows > 0) {
            $text .= sprintf(
                ' | Операций без цены с СПП: %d — %s',
                $sppMissingRows,
                $vatMissingRows > 0 ? 'выручка с СПП, НДС и прибыль рассчитаны по неполным данным' : 'выручка с СПП неполная',
            );
        }

        $style = (new Style())->setFontBold();

        return new Row([Cell::fromValue($text, $style)]);
    }

    private function buildHeaderRow(bool $selfBuyouts): Row
    {
        $style = (new Style())
            ->setFontBold()
            ->setFontColor(Color::WHITE)
            ->setBackgroundColor(self::HEADER_BG_COLOR)
            ->setCellAlignment(CellAlignment::CENTER)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER);

        $cells = [];
        foreach ($this->columns($selfBuyouts) as $column) {
            $cells[] = Cell::fromValue($column['label'], $style);
        }

        return new Row($cells);
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, Style> $styles keyed by column type
     */
    private function buildDataRow(bool $selfBuyouts, array $item, array $styles): Row
    {
        $cells = [];
        foreach ($this->columns($selfBuyouts) as $column) {
            $value = $item[$column['field']] ?? null;
            $cells[] = $this->buildTypedCell($value, $column['type'], $styles[$column['type']]);
        }

        return new Row($cells);
    }

    /**
     * @param array<string, mixed> $totals
     * @param array<string, Style> $styles keyed by column type, plus 'blank' for filler cells
     */
    private function buildTotalsRow(bool $selfBuyouts, array $totals, array $styles, string $label): Row
    {
        $cells = [];
        foreach ($this->columns($selfBuyouts) as $index => $column) {
            if (0 === $index) {
                $cells[] = Cell::fromValue($label, $styles['blank']);

                continue;
            }

            // Totals are computed per-listing and not aggregated for these fields.
            if (in_array($column['field'], ['title', 'marketplace', 'sellerArticle', 'tags', 'abcRevenue', 'abcProfit', 'costPriceUnit', 'stockQty', 'stockCapitalRub'], true)) {
                $cells[] = Cell::fromValue('', $styles['blank']);

                continue;
            }

            $value = $totals[$column['field']] ?? null;
            $cells[] = $this->buildTypedCell($value, $column['type'], $styles[$column['type']]);
        }

        return new Row($cells);
    }

    private function buildTypedCell(mixed $value, string $type, Style $style): Cell
    {
        if (null === $value) {
            return Cell::fromValue(null, $style);
        }

        return match ($type) {
            'money', 'percent' => Cell::fromValue((float) $value, $style),
            'integer' => Cell::fromValue((int) $value, $style),
            'number' => Cell::fromValue((float) $value, $style),
            'tags' => new StringCell($this->formatTags($value), $style),
            default => new StringCell((string) $value, $style),
        };
    }

    /**
     * @param mixed $value list<array{id: string, name: string}>
     */
    private function formatTags(mixed $value): string
    {
        if (!is_array($value)) {
            return '';
        }

        $names = [];
        foreach ($value as $tag) {
            if (is_array($tag) && isset($tag['name']) && is_string($tag['name'])) {
                $names[] = $tag['name'];
            }
        }

        return implode(', ', $names);
    }

    /**
     * @return array<string, Style>
     */
    private function buildDataStyles(): array
    {
        return [
            'blank' => new Style(),
            'string' => new Style(),
            'tags' => new Style(),
            'money' => (new Style())->setFormat(self::FORMAT_MONEY),
            'integer' => (new Style())->setFormat(self::FORMAT_INTEGER),
            'percent' => (new Style())->setFormat(self::FORMAT_PERCENT),
            'number' => (new Style())->setFormat(self::FORMAT_NUMBER),
        ];
    }

    /**
     * @return array<string, Style>
     */
    private function buildTotalsStyles(): array
    {
        return [
            'blank' => (new Style())->setFontBold(),
            'string' => (new Style())->setFontBold(),
            'money' => (new Style())->setFontBold()->setFormat(self::FORMAT_MONEY),
            'integer' => (new Style())->setFontBold()->setFormat(self::FORMAT_INTEGER),
            'percent' => (new Style())->setFontBold()->setFormat(self::FORMAT_PERCENT),
            'number' => (new Style())->setFontBold()->setFormat(self::FORMAT_NUMBER),
        ];
    }
}
