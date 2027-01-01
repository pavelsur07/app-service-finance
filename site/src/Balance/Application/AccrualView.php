<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Response\BalanceAccrualRule;
use App\Balance\Api\Response\BalanceAccrualTransfer;
use App\Balance\Api\Response\BalanceAccrualView;
use App\Balance\Api\Response\BalanceCashAccount;
use App\Balance\Api\Response\BalanceCashIssue;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Finance\Facade\FinanceFacade;

/** Начисления для экрана: состояние, правила и сверка. Без записи. */
final readonly class AccrualView
{
    public function __construct(private LedgerQuery $query, private CashPostingSettings $settings, private CashPresetCatalog $catalog, private AccrualReconciliation $reconciliation, private FinanceFacade $finance)
    {
    }

    public function view(string $companyId, string $actor): BalanceAccrualView
    {
        return $this->query->snapshot(function () use ($companyId, $actor): BalanceAccrualView {
            $book = $this->query->book($companyId);
            if (!$book || !$book['start_date'] || !$book['currency']) {
                throw new BalanceLedgerException('Сначала выберите дату начала учета и валюту.');
            }
            $settings = $this->settings->read($companyId);
            $plan = $this->catalog->accruals($companyId);
            $names = array_map(static fn (array $row): string => $row['name'], $plan['rows']);
            $categories = $this->finance->accrualCategories($companyId);
            foreach ($categories as $category) {
                $names['accrual:category:'.$category->id] = $category->name;
            }
            $rules = [];
            foreach ($names as $key => $name) {
                $rules[] = new BalanceAccrualRule($key, str_starts_with($key, 'accrual:source:') ? 'source' : 'category', $name, $settings['rules'][$key] ?? null, $plan['suggestions'][$key] ?? null);
            }

            return new BalanceAccrualView(
                $settings['revision'],
                null !== $settings['owner'] && null !== ($settings['accrualFrom'] ?? null),
                $actor === $settings['owner'],
                $settings['accrualFrom'] ?? null,
                $settings['accrualStart'] ?? null,
                (string) $book['start_date'],
                match (true) {
                    'RUB' !== $book['currency'] => 'Начисления доступны только для книги в рублях.',
                    !$book['initialized'] => 'Сначала проведите начальные остатки.',
                    [] === $categories => 'Состав прибыли не определён: в дереве ОПиУ нет статьи с кодом NET_PROFIT или формулы ссылаются друг на друга по кругу.',
                    null === $settings['owner'] => 'Сначала включите автоматическое проведение ДДС.',
                    $actor !== $settings['owner'] => 'Автоматическое проведение включил другой пользователь.',
                    default => null,
                },
                $rules,
                array_values(array_filter(BalanceCashAccount::listOf($this->settings->choices($companyId)), static fn (BalanceCashAccount $account): bool => 'counter' === $account->use)),
            );
        });
    }

    public function transfer(string $companyId, string $date): BalanceAccrualTransfer
    {
        $date = min(LedgerAmount::date($date)->format('Y-m-d'), CashPostingSettings::today());

        return $this->query->snapshot(function () use ($companyId, $date): BalanceAccrualTransfer {
            $report = $this->reconciliation->report($companyId, $date) ?? throw new BalanceLedgerException('Сначала включите начисления.');

            return new BalanceAccrualTransfer(
                $report['from'],
                $report['date'],
                $report['digest'],
                $report['matched'],
                $report['total'],
                $report['missing'],
                count($report['ready']),
                LedgerAmount::signedMinor($report['cost'], 'RUB'),
                $report['manualProfit'],
                $report['manual'],
                LedgerAmount::signedMinor($report['manualSum'], 'RUB'),
                $report['manualPartial'],
                BalanceCashIssue::listOf($report['manualIssues']),
                BalanceCashIssue::listOf($report['issues']),
            );
        });
    }
}
