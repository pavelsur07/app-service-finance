<?php

declare(strict_types=1);

namespace App\Report\Cashflow;

use App\Cash\Application\DTO\CashflowCategoryNode;
use App\Cash\Application\DTO\CashflowReportRow;
use App\Cash\Application\DTO\CashflowReportRowFilter;
use App\Cash\Application\DTO\MoneyAccountOpeningBalance;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Enum\Transaction\CashDirection;
use App\Cash\Enum\Transaction\CashflowFlowKind;
use App\Cash\Facade\CashFacade;
use App\Company\Entity\Company;
use App\Company\Entity\ProjectDirection;
use App\Company\Repository\ProjectDirectionRepository;
use App\Report\Exception\FxRateMissingException;
use App\Shared\Service\ReportPeriodCalendar;

final class CashflowReportBuilder
{
    private const NO_PROJECT_KEY = '__no_project__';
    private const NO_RESPONSIBILITY_CENTER_KEY = '__no_responsibility_center__';
    /** Знаков после запятой в остатках по валютам до пересчёта в рубли. */
    private const NATIVE_SCALE = 8;

    public function __construct(
        private CashFacade $cashFacade,
        private ProjectDirectionRepository $projectDirectionRepository,
    ) {
    }

    /**
     * Возвращает payload в том же формате, что и раньше. К нему добавлены:
     * `rubSwitch` — у компании есть иностранная валюта, отчёт можно смотреть в рублях;
     * `rub` — отчёт пересчитан в рубли (`visibleCurrencies`, `openings`, `closings` и итоги статей
     * тогда только в `RUB`): курсовая разница по периодам, остатки счетов на конец и контроль;
     * `rubUnavailable` — пересчёт запрошен, но курса нет: валюта и дата, вид остался «по валютам».
     */
    public function build(CashflowReportParams $params): array
    {
        $company = $params->company;
        $group = $params->group;
        $from = $params->from;
        $to = $params->to;

        $periods = ReportPeriodCalendar::periods($from, $to, $group);
        $periodCount = count($periods);

        $companyId = (string) $company->getId();
        $categories = $this->cashFacade->getCashflowCategoryTree($companyId);
        if ($params->isDashboardReconciliation()) {
            $categories = array_values(array_filter(
                $categories,
                fn (CashflowCategoryNode $category): bool => $this->categoryMatchesDashboardScope($category, $params),
            ));
        }
        $categoryMap = [];
        foreach ($categories as $cat) {
            $categoryMap[$cat->id] = [
                'entity' => $cat,
                'totals' => [],
            ];
        }

        $projectDirectionIds = null === $params->projectDirectionIds
            ? null
            : $this->expandProjectDirectionIds(
                $params->projectDirectionIds,
                $company,
                $params->availableProjectDirections,
            );
        $responsibilityCenterIds = $params->responsibilityCenterIds;
        $filtersActive = $params->isDashboardReconciliation()
            || null !== $projectDirectionIds
            || null !== $responsibilityCenterIds
            || null !== $params->responsibilityCenterId;
        $emptyFilter = [] === $projectDirectionIds || [] === $responsibilityCenterIds;

        if ($emptyFilter) {
            $rows = [];
        } else {
            $rows = $this->transactionRows($companyId, $from, $to, new CashflowReportRowFilter(
                dashboardScope: $params->isDashboardReconciliation(),
                dashboardCurrency: $params->dashboardCurrency?->value,
                dashboardFlowKind: $params->dashboardFlowKind(),
                projectDirectionIds: $projectDirectionIds,
                responsibilityCenterIds: $responsibilityCenterIds,
                responsibilityCenterId: $params->responsibilityCenterId,
            ));
        }

        if ($filtersActive) {
            $companyRows = $this->transactionRows($companyId, $from, $to, new CashflowReportRowFilter(
                currency: $params->isDashboardReconciliation() ? $params->dashboardCurrency?->value : null,
            ));
        } else {
            $companyRows = $rows;
        }

        $accountOpenings = $this->cashFacade->getReportOpeningBalances(
            $companyId,
            $from,
            $params->isDashboardReconciliation() ? $params->dashboardCurrency?->value : null,
        );

        // Сверка с дашбордом идёт в одной валюте — пересчитывать нечего.
        $foreignCurrencies = $params->isDashboardReconciliation() ? [] : $this->foreignCurrencies($accountOpenings, $companyRows);
        $rub = null;
        $rubUnavailable = null;
        if ($params->inRub && [] !== $foreignCurrencies) {
            try {
                $rub = $this->inRubles($companyId, $from, $to, $periods, $foreignCurrencies, $filtersActive ? $rows : null, $companyRows, $accountOpenings, $categoryMap);
                // Статьи и матрица Проект×ЦФО считаются ниже из пересчитанных строк; остатки по
                // валютам — по-прежнему из исходных `$companyRows`, в рублях их заменяет `$rub`.
                $rows = $rub['rows'];
            } catch (FxRateMissingException $e) {
                // Курса нет — отчёт остаётся по валютам: подставлять курс нельзя.
                $rubUnavailable = ['currency' => $e->currency, 'date' => $e->date];
            }
        }

        foreach ($rows as $row) {
            $catId = $row['category'];
            if (!$catId || !isset($categoryMap[$catId])) {
                continue;
            }

            $amount = $this->signedAmount($row);
            $currency = $row['currency'];
            $periodIndex = $this->findPeriodIndex($periods, $row['occurredAt']);
            if (null === $periodIndex) {
                continue;
            }

            if (!isset($categoryMap[$catId]['totals'][$currency])) {
                $categoryMap[$catId]['totals'][$currency] = array_fill(0, $periodCount, 0.0);
            }

            $categoryMap[$catId]['totals'][$currency][$periodIndex] += $amount;
        }

        $companyTotals = [];
        $movedCurrencies = [];
        foreach ($companyRows as $row) {
            // Операция без статьи в итоги не входит, но валюта с ней не пустая.
            $movedCurrencies[$row['currency']] = true;
            $catId = $row['category'];
            if (!$catId || (!$params->isDashboardReconciliation() && !isset($categoryMap[$catId]))) {
                continue;
            }

            $amount = $this->signedAmount($row);
            $currency = $row['currency'];
            $periodIndex = $this->findPeriodIndex($periods, $row['occurredAt']);
            if (null === $periodIndex) {
                continue;
            }

            $companyTotals[$currency][$periodIndex] = ($companyTotals[$currency][$periodIndex] ?? 0) + $amount;
        }

        foreach (array_reverse($categories) as $cat) {
            $parentId = $cat->parentId;
            if (null !== $parentId && isset($categoryMap[$parentId])) {
                $childTotals = $categoryMap[$cat->id]['totals'];
                foreach ($childTotals as $currency => $vals) {
                    if (!isset($categoryMap[$parentId]['totals'][$currency])) {
                        $categoryMap[$parentId]['totals'][$currency] = array_fill(0, $periodCount, 0.0);
                    }

                    foreach ($vals as $idx => $val) {
                        $categoryMap[$parentId]['totals'][$currency][$idx] += $val;
                    }
                }
            }
        }

        $rootCategories = [];
        foreach ($categories as $cat) {
            if (null === $cat->parentId) {
                $rootCategories[] = $cat;
            }
        }

        $categoryTree = $this->buildCategoryTree($categories);

        $openingByCurrency = [];
        foreach ($accountOpenings as $accountOpening) {
            $opening = (float) $accountOpening->openingBalance;
            $currency = $accountOpening->currency;
            $openingByCurrency[$currency] = ($openingByCurrency[$currency] ?? 0) + $opening;
        }

        $openings = [];
        $closings = [];
        $currencies = array_values(array_unique(array_merge(array_keys($openingByCurrency), array_keys($companyTotals))));
        foreach ($currencies as $currency) {
            $opening = $openingByCurrency[$currency] ?? 0.0;
            $openings[$currency] = [];
            $closings[$currency] = [];
            $current = $opening;
            for ($i = 0; $i < $periodCount; ++$i) {
                $openings[$currency][$i] = $current;
                $net = $companyTotals[$currency][$i] ?? 0;
                $current += $net;
                $closings[$currency][$i] = $current;
            }
        }

        $visibleCurrencies = $this->visibleCurrencies($currencies, $openingByCurrency, $movedCurrencies);
        if (null !== $rub) {
            $openings = [FiatCurrency::RUB->value => $rub['openings']];
            $closings = [FiatCurrency::RUB->value => $rub['closings']];
            $visibleCurrencies = [FiatCurrency::RUB->value];
        }

        $tree = $this->buildCategoryTotalsTree($categories, $categoryMap);

        $dashboardReconciliation = null;
        if ($params->isDashboardReconciliation()) {
            $dashboardReconciliation = $this->buildDashboardReconciliation($params);
        }

        // Базовые параметры перехода в «Транзакции ДДС» — тот же охват строк, что посчитан выше
        // (проекты уже с раскрытыми дочерними). Режим сверки исключает переводы и технические
        // статьи, список так не фильтрует — там ссылок нет.
        $drilldownCenterIds = $responsibilityCenterIds
            ?? (null === $params->responsibilityCenterId ? null : [$params->responsibilityCenterId]);
        $drilldown = $params->isDashboardReconciliation() ? null : array_filter([
            'projectIds' => null === $projectDirectionIds ? null : implode(',', $projectDirectionIds),
            'centerIds' => null === $drilldownCenterIds ? null : implode(',', $drilldownCenterIds),
        ], static fn (?string $value): bool => null !== $value && '' !== $value);

        return [
            'company' => $company,
            'group' => $group,
            'responsibility_center_id' => $params->responsibilityCenterId,
            'project_direction_ids' => $params->projectDirectionIds,
            'responsibility_center_ids' => $params->responsibilityCenterIds,
            'date_from' => $from,
            'date_to' => $to,
            'periods' => $periods,
            'categories' => $rootCategories,
            'categoryTotals' => $categoryMap,
            'openings' => $openings,
            'closings' => $closings,
            'visibleCurrencies' => $visibleCurrencies,
            'rubSwitch' => [] !== $foreignCurrencies,
            'rub' => null === $rub ? null : [
                'fxDifference' => $rub['fxDifference'],
                'accounts' => $rub['accounts'],
                'control' => $rub['control'],
            ],
            'rubUnavailable' => $rubUnavailable,
            'tree' => $tree,
            'categoryTree' => $categoryTree,
            'projectCenterMatrix' => $this->buildProjectCenterMatrix($rows, $periods),
            'dashboardReconciliation' => $dashboardReconciliation,
            'drilldown' => $drilldown,
        ];
    }

    /**
     * Валюты, которым страница отчёта рисует таблицу: с входящим остатком или операциями
     * компании за период (фильтры Проекты/ЦФО не влияют), рубли первыми, остальные по коду.
     * Пусты все — все, как раньше. Выгрузка и API читают `openings` и от списка не зависят.
     *
     * Остаток сравнивается с нулём точно, без порога в копейку: крипто-кошелёк с остатком
     * меньше 0,005 скрывать нельзя, а лишняя нулевая таблица — прежнее поведение.
     *
     * @param list<string> $currencies
     * @param array<string, float> $openingByCurrency
     * @param array<string, true> $movedCurrencies
     *
     * @return list<string>
     */
    private function visibleCurrencies(array $currencies, array $openingByCurrency, array $movedCurrencies): array
    {
        $visible = array_values(array_filter(
            $currencies,
            static fn (string $currency): bool => isset($movedCurrencies[$currency]) || 0.0 !== ($openingByCurrency[$currency] ?? 0.0),
        ));
        $visible = [] === $visible ? $currencies : $visible;
        usort($visible, static fn (string $a, string $b): int => [FiatCurrency::RUB->value !== $a, $a] <=> [FiatCurrency::RUB->value !== $b, $b]);

        return $visible;
    }

    /**
     * Иностранные валюты отчёта: счёт с ненулевым входящим остатком или операция периода.
     *
     * @param list<MoneyAccountOpeningBalance> $accountOpenings
     * @param list<array<string, mixed>> $companyRows
     *
     * @return list<string>
     */
    private function foreignCurrencies(array $accountOpenings, array $companyRows): array
    {
        $currencies = [];
        foreach ($accountOpenings as $accountOpening) {
            if (0 !== bccomp($accountOpening->openingBalance, '0', self::NATIVE_SCALE)) {
                $currencies[$accountOpening->currency] = true;
            }
        }
        foreach ($companyRows as $row) {
            $currencies[(string) $row['currency']] = true;
        }
        unset($currencies[FiatCurrency::RUB->value]);
        $currencies = array_keys($currencies);
        sort($currencies);

        return $currencies;
    }

    /**
     * Отчёт в рублях по курсу ЦБ РФ; правила пересчёта — `CashflowRubValuation`.
     *
     * Сальдо периода — остатки по валютам (входящие остатки счетов плюс те же операции, что и в
     * виде «по валютам»), оценённые по курсу: на начало — на день перед периодом, на конец — на
     * его последний день. Поэтому сальдо на конец периода равно сальдо на начало следующего, а
     * курсовая разница = конец − начало − потоки периода в рублях. Сальдо и разница считаются
     * по компании: фильтры Проекты/ЦФО сужают только статьи (`$filteredRows`).
     *
     * @param list<array{label: string, start: \DateTimeImmutable, end: \DateTimeImmutable}> $periods
     * @param non-empty-list<string> $foreignCurrencies
     * @param list<array<string, mixed>>|null $filteredRows строки под фильтрами; null — фильтров нет
     * @param list<array<string, mixed>> $companyRows
     * @param list<MoneyAccountOpeningBalance> $accountOpenings
     * @param array<string, array{entity: CashflowCategoryNode, totals: array<string, array<int, float>>}> $categoryMap
     *
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     openings: list<float>,
     *     closings: list<float>,
     *     fxDifference: list<float>,
     *     accounts: list<array{name: string, currency: string, balance: string, rate: string, rateDate: ?string, rub: string}>,
     *     control: array{transfersNet: string, closing: string, accountsTotal: string, discrepancy: string}
     * }
     *
     * @throws FxRateMissingException
     */
    private function inRubles(
        string $companyId,
        \DateTimeImmutable $from,
        \DateTimeImmutable $to,
        array $periods,
        array $foreignCurrencies,
        ?array $filteredRows,
        array $companyRows,
        array $accountOpenings,
        array $categoryMap,
    ): array {
        $valuation = new CashflowRubValuation(
            // Со дня перед началом: по его курсу оценивается входящий остаток.
            $this->cashFacade->getFxRateTable($foreignCurrencies, $from->modify('-1 day'), $to),
            $this->cashFacade->listRubValuedTransferLegs($companyId, $from, $to),
        );
        $inRubles = static fn (array $row): array => [
            ...$row,
            'amount' => null === $row['amount'] ? null : $valuation->flow((string) $row['transaction_id'], (string) $row['amount'], (string) $row['currency'], $row['occurredAt']),
            'currency' => FiatCurrency::RUB->value,
        ];
        $rubCompanyRows = array_map($inRubles, $companyRows);

        $flows = array_fill(0, \count($periods), '0.00');
        $transfersNet = '0.00';
        $nativeNet = [];
        foreach ($companyRows as $index => $row) {
            // Тот же охват, что у остатков вида «по валютам»: операция со статьёй компании.
            $categoryId = $row['category'];
            $period = $this->findPeriodIndex($periods, $row['occurredAt']);
            if (!$categoryId || !isset($categoryMap[$categoryId]) || null === $period) {
                continue;
            }

            $currency = (string) $row['currency'];
            $nativeNet[$currency][$period] = bcadd($nativeNet[$currency][$period] ?? '0', $this->signedDecimal($row), self::NATIVE_SCALE);
            $rubAmount = $this->signedDecimal($rubCompanyRows[$index]);
            $flows[$period] = bcadd($flows[$period], $rubAmount, 2);
            if (CashflowFlowKind::TECHNICAL === $categoryMap[$categoryId]['entity']->flowKind) {
                $transfersNet = bcadd($transfersNet, $rubAmount, 2);
            }
        }

        $balances = [];
        foreach ($accountOpenings as $accountOpening) {
            $balances[$accountOpening->currency] = bcadd($balances[$accountOpening->currency] ?? '0', $accountOpening->openingBalance, self::NATIVE_SCALE);
        }
        $openings = [];
        $closings = [];
        $fxDifference = [];
        $closing = '0.00';
        foreach ($periods as $index => $period) {
            // Первый период открывается с начала отчёта, а не календарного периода.
            $opening = $this->rubTotal($valuation, $balances, (0 === $index ? $from : $period['start'])->modify('-1 day'));
            foreach ($nativeNet as $currency => $netByPeriod) {
                $balances[$currency] = bcadd($balances[$currency] ?? '0', $netByPeriod[$index] ?? '0', self::NATIVE_SCALE);
            }
            $closing = $this->rubTotal($valuation, $balances, $period['end']);
            $openings[] = (float) $opening;
            $closings[] = (float) $closing;
            $fxDifference[] = (float) bcsub(bcsub($closing, $opening, 2), $flows[$index], 2);
        }

        $accounts = [];
        $accountBalances = [];
        foreach ($this->cashFacade->getReportOpeningBalances($companyId, $to->modify('+1 day')) as $account) {
            if (0 === bccomp($account->openingBalance, '0', self::NATIVE_SCALE)) {
                continue;
            }
            $accountBalances[$account->currency] = bcadd($accountBalances[$account->currency] ?? '0', $account->openingBalance, self::NATIVE_SCALE);
            $accounts[] = [
                'name' => $account->accountName,
                'currency' => $account->currency,
                'balance' => $account->openingBalance,
                'rate' => $valuation->rate($account->currency, $to),
                'rateDate' => $valuation->rateDate($account->currency, $to),
                'rub' => $valuation->onDate($account->openingBalance, $account->currency, $to),
            ];
        }
        // Итог — по валютам, как сальдо: сумма округлённых эквивалентов счетов разошлась бы с ним на копейки.
        $accountsTotal = $this->rubTotal($valuation, $accountBalances, $to);
        usort($accounts, static fn (array $a, array $b): int => [FiatCurrency::RUB->value !== $a['currency'], $a['currency'], $a['name']] <=> [FiatCurrency::RUB->value !== $b['currency'], $b['currency'], $b['name']]);

        return [
            'rows' => null === $filteredRows ? $rubCompanyRows : array_map($inRubles, $filteredRows),
            'openings' => $openings,
            'closings' => $closings,
            'fxDifference' => $fxDifference,
            'accounts' => $accounts,
            'control' => [
                // Переводы и конвертации в сумме дают ноль; остаток — пары без перевода.
                'transfersNet' => $transfersNet,
                'closing' => $closing,
                // Расчётное сальдо расходится с остатками счетов, когда есть операции без статьи.
                'accountsTotal' => $accountsTotal,
                'discrepancy' => bcsub($closing, $accountsTotal, 2),
            ],
        ];
    }

    /**
     * @param array<string, string> $balances остаток по валюте
     */
    private function rubTotal(CashflowRubValuation $valuation, array $balances, \DateTimeImmutable $date): string
    {
        $total = '0.00';
        foreach ($balances as $currency => $balance) {
            $total = bcadd($total, $valuation->onDate($balance, $currency, $date), 2);
        }

        return $total;
    }

    /**
     * @param list<string> $selectedIds
     * @param list<ProjectDirection>|null $availableProjectDirections
     *
     * @return list<string>
     */
    private function expandProjectDirectionIds(
        array $selectedIds,
        Company $company,
        ?array $availableProjectDirections,
    ): array {
        if ([] === $selectedIds) {
            return [];
        }

        $available = [];
        $children = [];
        $projects = $availableProjectDirections ?? $this->projectDirectionRepository->findByCompany($company);
        foreach ($projects as $project) {
            if ($project->getCompany()->getId() !== $company->getId()) {
                continue;
            }

            $projectId = (string) $project->getId();
            $available[$projectId] = true;
            $parentId = $project->getParent()?->getId();
            if (null !== $parentId) {
                $children[(string) $parentId][] = $projectId;
            }
        }

        $expanded = [];
        $collect = static function (string $projectId) use (&$collect, &$expanded, $available, $children): void {
            if (!isset($available[$projectId]) || isset($expanded[$projectId])) {
                return;
            }

            $expanded[$projectId] = $projectId;
            foreach ($children[$projectId] ?? [] as $childId) {
                $collect($childId);
            }
        };
        foreach ($selectedIds as $selectedId) {
            $collect($selectedId);
        }

        return array_values($expanded);
    }

    /**
     * Строки отчёта в прежнем виде массива — ниже по коду отчёт работает с ним.
     *
     * @return list<array<string, mixed>>
     */
    private function transactionRows(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to, CashflowReportRowFilter $filter): array
    {
        return array_map(static fn (CashflowReportRow $row): array => [
            'category' => $row->categoryId,
            'project_id' => $row->projectId,
            'project_name' => $row->projectName,
            'responsibility_center_id' => $row->responsibilityCenterId,
            'direction' => $row->direction,
            'amount' => $row->amount,
            'currency' => $row->currency,
            'occurredAt' => $row->occurredAt,
            'transaction_id' => $row->transactionId,
        ], $this->cashFacade->listCashflowReportRows($companyId, $from, $to, $filter));
    }

    /**
     * Presentation categories mirror the same aggregator scope as the dashboard row filter.
     */
    private function categoryMatchesDashboardScope(
        CashflowCategoryNode $category,
        CashflowReportParams $params,
    ): bool {
        if (CashflowFlowKind::TECHNICAL === $category->flowKind) {
            return false;
        }

        $flowKind = $params->dashboardFlowKind();
        if (null === $flowKind) {
            return true;
        }

        return $flowKind === $category->flowKind
            && !\in_array($category->systemCode, [
                CashflowCategory::CODE_UNALLOCATED,
                CashflowCategory::SYSTEM_UNALLOCATED,
            ], true);
    }

    /** @return array{mode:string,activity:string,currency:string,inflow:string,outflow:string,net:string} */
    private function buildDashboardReconciliation(CashflowReportParams $params): array
    {
        $currency = $params->dashboardCurrency ?? FiatCurrency::RUB;
        $turnover = $this->cashFacade->sumGrossTurnoverExcludingTransfers(
            (string) $params->company->getId(),
            $params->from,
            $params->to,
            $currency->value,
            $params->dashboardFlowKind(),
        );
        $inflow = bcadd($turnover['inflow'], '0', $currency->scale());
        $outflow = bcadd($turnover['outflow'], '0', $currency->scale());

        return [
            'mode' => 'dashboard',
            'activity' => $params->dashboardActivity ?? 'all',
            'currency' => $currency->value,
            'inflow' => $inflow,
            'outflow' => $outflow,
            'net' => bcsub($inflow, $outflow, $currency->scale()),
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param list<array{label:string,start:\DateTimeInterface,end:\DateTimeInterface}> $periods
     *
     * @return array{
     *     currencies:list<string>,
     *     rowsByCenter:list<array<string,mixed>>,
     *     rowsByProject:list<array<string,mixed>>
     * }
     */
    private function buildProjectCenterMatrix(array $rows, array $periods): array
    {
        $periodCount = count($periods);
        $pairs = [];
        $currencies = [];

        foreach ($rows as $row) {
            $periodIndex = $this->findPeriodIndex($periods, $row['occurredAt']);
            if (null === $periodIndex) {
                continue;
            }

            $projectId = $row['project_id'] ?? null;
            $projectKey = null === $projectId ? self::NO_PROJECT_KEY : (string) $projectId;
            $centerId = $row['responsibility_center_id'] ?? null;
            $centerKey = null === $centerId ? self::NO_RESPONSIBILITY_CENTER_KEY : (string) $centerId;
            $pairKey = $centerKey.'|'.$projectKey;
            $currency = (string) $row['currency'];
            $currencies[$currency] = $currency;

            if (!isset($pairs[$pairKey])) {
                $pairs[$pairKey] = [
                    'project_key' => $projectKey,
                    'project_id' => null === $projectId ? null : (string) $projectId,
                    'project_name' => $row['project_name'] ?? 'Без проекта',
                    'responsibility_center_key' => $centerKey,
                    'responsibility_center_id' => null === $centerId ? null : (string) $centerId,
                    'responsibility_center_name' => null === $centerId ? 'Не задано' : null,
                    'totals' => [],
                ];
            }

            if (!isset($pairs[$pairKey]['totals'][$currency])) {
                $pairs[$pairKey]['totals'][$currency] = array_fill(0, $periodCount, 0.0);
            }

            $pairs[$pairKey]['totals'][$currency][$periodIndex] += $this->signedAmount($row);
        }

        $rowsByCenter = array_values($pairs);
        usort(
            $rowsByCenter,
            static fn (array $a, array $b): int => [
                $a['responsibility_center_name'] ?? $a['responsibility_center_id'] ?? '',
                $a['project_name'],
            ] <=> [
                $b['responsibility_center_name'] ?? $b['responsibility_center_id'] ?? '',
                $b['project_name'],
            ],
        );

        $rowsByProject = $rowsByCenter;
        usort(
            $rowsByProject,
            static fn (array $a, array $b): int => [
                $a['project_name'],
                $a['responsibility_center_name'] ?? $a['responsibility_center_id'] ?? '',
            ] <=> [
                $b['project_name'],
                $b['responsibility_center_name'] ?? $b['responsibility_center_id'] ?? '',
            ],
        );

        return [
            'currencies' => array_values($currencies),
            'rowsByCenter' => $rowsByCenter,
            'rowsByProject' => $rowsByProject,
        ];
    }

    /**
     * @param array<string,mixed> $row
     */
    private function signedAmount(array $row): float
    {
        $direction = $row['direction'] instanceof CashDirection
            ? $row['direction']->value
            : $row['direction'];

        return $direction === CashDirection::OUTFLOW->value
            ? -abs((float) $row['amount'])
            : abs((float) $row['amount']);
    }

    /**
     * Сумма строки со знаком направления — decimal string для точных итогов в рублях.
     *
     * @param array<string, mixed> $row
     */
    private function signedDecimal(array $row): string
    {
        $amount = ltrim((string) $row['amount'], '-');

        return CashDirection::OUTFLOW === $row['direction'] ? '-'.$amount : $amount;
    }

    /**
     * @param list<CashflowCategoryNode> $categories // список в порядке обхода дерева (getCashflowCategoryTree)
     *
     * @return array<int, array{id:string,name:string,parentId:?string,level:int,order:int}>
     */
    private function buildCategoryTree(array $categories): array
    {
        $result = [];
        $order = 0;

        // Подготовим быстрый доступ по id
        $byId = [];
        foreach ($categories as $c) {
            $byId[$c->id] = $c;
        }

        // Плоский список в текущем порядке (ожидается depth-first из репозитория)
        foreach ($categories as $c) {
            // Число предков, не больше 4 (итого 5 уровней: 0..4); у корня level = 1.
            $level = min($c->level - 1, 4);

            $result[] = [
                'id' => $c->id,
                'name' => $c->name,
                'parentId' => null !== $c->parentId && isset($byId[$c->parentId])
                    ? $c->parentId
                    : null,
                'level' => $level,
                'order' => $order++,
            ];
        }

        return $result;
    }

    /**
     * Собирает иерархию категорий с их суммами по периодам (из $categoryMap['totals']).
     * Формат узла:
     * [
     *   'id'      => string,
     *   'name'    => string,
     *   'level'   => int,   // 0..4
     *   'totals'  => array, // ['RUB' => [..по периодам..], ...]
     *   'children'=> array<node>
     * ].
     *
     * @param list<CashflowCategoryNode> $allCategories // список в порядке обхода дерева
     * @param array<string,array{entity:CashflowCategoryNode, totals:array<string,array<int,float>>}> $categoryMap
     *
     * @return array<int,array>
     */
    private function buildCategoryTotalsTree(array $allCategories, array $categoryMap): array
    {
        // Индексы
        $byId = [];
        foreach ($allCategories as $cat) {
            $byId[$cat->id] = $cat;
        }

        $children = [];
        foreach ($allCategories as $cat) {
            $id = $cat->id;
            $pid = $cat->parentId;
            if (null !== $pid && !isset($byId[$pid])) {
                $pid = null;
            }
            $children[$pid][] = $id; // pid=null → корни
        }

        // Рекурсивный сбор узла
        $makeNode = static function (string $id, int $level) use (&$makeNode, $children, $byId, $categoryMap): array {
            $cat = $byId[$id];
            // уровень ограничим 0..4
            $lvl = max(0, min(4, $level));
            $totals = $categoryMap[$id]['totals'] ?? [];

            $node = [
                'id' => $id,
                'name' => $cat->name,
                'level' => $lvl,
                'totals' => $totals,    // уже агрегировано (с учётом детей — см. логику выше в build)
                'children' => [],
            ];

            foreach ($children[$id] ?? [] as $childId) {
                $node['children'][] = $makeNode($childId, $lvl + 1);
            }

            return $node;
        };

        // Корни в исходном порядке (как пришли из репозитория)
        $tree = [];
        foreach ($children[null] ?? [] as $rootId) {
            $tree[] = $makeNode($rootId, 0);
        }

        return $tree;
    }

    private function findPeriodIndex(array $periods, \DateTimeInterface $date): ?int
    {
        foreach ($periods as $idx => $p) {
            if ($date >= $p['start'] && $date <= $p['end']) {
                return $idx;
            }
        }

        return null;
    }
}
