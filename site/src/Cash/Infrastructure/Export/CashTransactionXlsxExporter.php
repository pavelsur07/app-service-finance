<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Export;

use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Entity\Company;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Выгружает операции ДДС в xlsx: весь отфильтрованный набор, без пагинации.
 */
final readonly class CashTransactionXlsxExporter
{
    public const HEADERS = [
        'Дата',
        'Счет / Касса',
        'Сумма',
        'Категория ДДС',
        'Примечание',
        'Контрагент',
        'Родительская категория',
        'Полный путь категории',
    ];

    private const FORMAT_DATE = 'dd.mm.yyyy';
    // Без суффикса ₽: у операции своя валюта, подписывать всё рублём нельзя.
    private const FORMAT_MONEY = '#,##0.00';

    private const HEADER_BG_COLOR = '2563EB';

    public function __construct(
        private CashTransactionRepository $transactionRepository,
        private CashflowCategoryRepository $categoryRepository,
    ) {
    }

    /**
     * @param array<string, string|null> $filters
     */
    public function export(Company $company, array $filters, string $outputPath): void
    {
        $dateStyle = (new Style())->setFormat(self::FORMAT_DATE);
        $moneyStyle = (new Style())->setFormat(self::FORMAT_MONEY);

        $writer = new Writer();
        $writer->openToFile($outputPath);

        try {
            $writer->getCurrentSheet()->setName('Операции ДДС');
            $writer->addRow($this->buildHeaderRow());

            $rows = $this->transactionRepository->iterateByCompanyWithFilters($company, $filters);
            $categories = $this->categoryLabels($company);
            foreach ($rows as $row) {
                $writer->addRow($this->buildDataRow($row, $categories[$row['categoryId']] ?? null, $dateStyle, $moneyStyle));
            }
        } finally {
            $writer->close();
        }
    }

    /** @return array<string, array{name: string, parent: string, path: string}> */
    private function categoryLabels(Company $company): array
    {
        $byId = [];
        foreach ($this->categoryRepository->findBy(['company' => $company]) as $category) {
            $byId[(string) $category->getId()] = $category;
        }

        $labels = [];
        foreach ($byId as $id => $category) {
            $parentId = $category->getParent()?->getId();
            $names = [];
            // Останавливаемся на границе компании или на повторном узле старого дерева.
            $nodeId = $id;
            while (isset($byId[$nodeId]) && !isset($names[$nodeId])) {
                $node = $byId[$nodeId];
                $names[$nodeId] = $node->getName();
                $nodeId = $node->getParent()?->getId();
            }
            $labels[$id] = [
                'name' => $category->getName(),
                'parent' => isset($byId[$parentId]) ? $byId[$parentId]->getName() : '',
                'path' => implode(' → ', array_reverse($names)),
            ];
        }

        return $labels;
    }

    private function buildHeaderRow(): Row
    {
        $style = (new Style())
            ->setFontBold()
            ->setFontColor(Color::WHITE)
            ->setBackgroundColor(self::HEADER_BG_COLOR)
            ->setCellAlignment(CellAlignment::CENTER)
            ->setCellVerticalAlignment(CellVerticalAlignment::CENTER);

        return new Row(array_map(
            static fn (string $label): Cell => Cell::fromValue($label, $style),
            self::HEADERS,
        ));
    }

    /**
     * @param array{
     *     occurredAt: \DateTimeImmutable,
     *     direction: CashDirection,
     *     amount: string,
     *     accountName: string,
     *     categoryId: ?string,
     *     categoryName: ?string,
     *     description: ?string,
     *     counterpartyName: ?string
     * } $row
     * @param array{name: string, parent: string, path: string}|null $category
     */
    private function buildDataRow(array $row, ?array $category, Style $dateStyle, Style $moneyStyle): Row
    {
        $amount = (float) $row['amount'];
        if (CashDirection::OUTFLOW === $row['direction']) {
            $amount = -$amount;
        }

        return new Row([
            Cell::fromValue($row['occurredAt'], $dateStyle),
            new StringCell((string) $row['accountName'], null),
            Cell::fromValue($amount, $moneyStyle),
            new StringCell($category['name'] ?? $row['categoryName'] ?? '', null),
            new StringCell((string) ($row['description'] ?? ''), null),
            new StringCell((string) ($row['counterpartyName'] ?? ''), null),
            new StringCell($category['parent'] ?? '', null),
            new StringCell($category['path'] ?? $row['categoryName'] ?? 'Без категории', null),
        ]);
    }
}
