<?php

declare(strict_types=1);

namespace App\Finance\DTO;

/**
 * Итог списка документов ОПиУ по всей выборке фильтра. income/expense/result — рубли (основная
 * строка полосы итога); документы в иностранной валюте входят в них после withForeignInRub() —
 * по курсу ЦБ на дату оплаты. Те же суммы в самой валюте — справочно, others().
 */
final readonly class DocumentListTotalsDTO
{
    public string $income;
    public string $expense;
    public string $result;
    /** @var list<DocumentCurrencyTotalsDTO> */
    private array $others;

    /**
     * @param list<DocumentCurrencyTotalsDTO> $currencies
     * @param bool $hasUnconverted у части валютных операций нет курса ЦБ, в рублёвый итог они не вошли
     */
    public function __construct(
        public int $documents,
        public int $operations,
        private array $currencies,
        string $foreignIncome = '0',
        string $foreignExpense = '0',
        public bool $hasUnconverted = false,
    ) {
        $rub = null;
        $others = [];
        foreach ($currencies as $totals) {
            if ('RUB' === strtoupper($totals->currency)) {
                $rub = $totals;
            } else {
                $others[] = $totals;
            }
        }
        usort($others, static fn (DocumentCurrencyTotalsDTO $a, DocumentCurrencyTotalsDTO $b): int => $a->currency <=> $b->currency);

        $rub ??= new DocumentCurrencyTotalsDTO('RUB', '0', '0');
        $this->income = bcadd($rub->income, $foreignIncome, 2);
        $this->expense = bcadd($rub->expense, $foreignExpense, 2);
        $this->result = bcsub($this->income, $this->expense, 2);
        $this->others = $others;
    }

    /**
     * Тот же итог, где рублёвые суммы включают валютные операции, пересчитанные в рубли.
     */
    public function withForeignInRub(string $income, string $expense, bool $hasUnconverted): self
    {
        return new self($this->documents, $this->operations, $this->currencies, $income, $expense, $hasUnconverted);
    }

    /**
     * Итог из двух агрегатов списка: обычные документы уже просуммированы запросом по валютам,
     * marketplace_pl — вклады по природе, уже приведённые вызывающим к знаку регистра ОПиУ
     * (доход amount, расход −amount; итог может быть отрицательным).
     *
     * @param list<array{currency: string, documents: int|string, operations: int|string, incomeTotal: string|null, expenseTotal: string|null}> $plain
     * @param list<array{currency: string, bucket: string, amount: string}> $marketplace
     */
    public static function fromAggregates(array $plain, array $marketplace): self
    {
        $documents = 0;
        $operations = 0;
        /** @var array<string, array{income: string, expense: string}> $byCurrency */
        $byCurrency = [];
        foreach ($plain as $row) {
            $documents += (int) $row['documents'];
            $operations += (int) $row['operations'];
            $byCurrency[$row['currency']] = [
                'income' => bcadd((string) ($row['incomeTotal'] ?? '0'), '0', 2),
                'expense' => bcadd((string) ($row['expenseTotal'] ?? '0'), '0', 2),
            ];
        }
        foreach ($marketplace as $row) {
            $key = 'INCOME' === $row['bucket'] ? 'income' : 'expense';
            $byCurrency[$row['currency']] ??= ['income' => '0.00', 'expense' => '0.00'];
            $byCurrency[$row['currency']][$key] = bcadd($byCurrency[$row['currency']][$key], $row['amount'], 2);
        }

        $currencies = [];
        foreach ($byCurrency as $currency => $sums) {
            $currencies[] = new DocumentCurrencyTotalsDTO($currency, $sums['income'], $sums['expense']);
        }

        return new self($documents, $operations, $currencies);
    }

    /**
     * @return list<DocumentCurrencyTotalsDTO>
     */
    public function others(): array
    {
        return $this->others;
    }
}
