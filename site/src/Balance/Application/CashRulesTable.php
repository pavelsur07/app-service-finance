<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Response\BalanceCashAccount;
use App\Balance\Api\Response\BalanceCashPartyOffer;
use App\Balance\Api\Response\BalanceCashRule;
use App\Balance\Api\Response\BalanceCashRules;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CounterpartyFacade;

/**
 * Вкладка «Правила»: все назначения одной таблицей, в том числе недоступные. Один проход операций, без записи.
 *
 * @phpstan-import-type Choices from CashPostingSettings
 */
final readonly class CashRulesTable
{
    public function __construct(
        private LedgerQuery $query,
        private CashPostingSettings $settings,
        private CashPresetCatalog $catalog,
        private CashOperations $operations,
        private CashFacade $cash,
        private CounterpartyFacade $parties,
    ) {
    }

    public function view(string $companyId): BalanceCashRules
    {
        return $this->query->snapshot(fn (): BalanceCashRules => $this->build($companyId));
    }

    private function build(string $companyId): BalanceCashRules
    {
        $book = $this->query->book($companyId);
        if (!$book || !$book['start_date'] || !$book['currency']) {
            throw new BalanceLedgerException('Сначала выберите дату начала учета и валюту.');
        }
        $settings = $this->settings->read($companyId);
        $rules = $settings['rules'];
        $choices = $this->settings->choices($companyId);
        $plan = $this->catalog->build($companyId);
        $counts = $this->counts($companyId, (string) $book['start_date'], (string) $book['currency'], $rules);

        // Строки шаблона, затем сохранённые правила, для которых строки нет: статья или счёт ДДС отключены.
        $rows = array_map(static fn (array $row): ?string => null, $plan['rows']);
        $exceptions = $single = [];
        foreach (array_keys($rules) as $key) {
            $parts = explode(':', $key);
            if ('tx' === $parts[0]) {
                $single[$parts[1]] = true;
                continue;
            }
            $parent = $key;
            if ('party' === $parts[0]) {
                $parent = 'category:'.$parts[2].':'.$parts[3];
                $exceptions[$parent][] = $key;
            }
            if (!array_key_exists($parent, $rows)) {
                $rows[$parent] = 'money' === $parts[0] ? 'money' : 'category';
            }
        }
        $categories = array_column($this->cash->getCashflowCategoryTree($companyId), 'name', 'id');
        $money = array_column($this->cash->listMoneyAccounts($companyId, false), 'name', 'id');
        $partyIds = array_map(static fn (string $key): string => explode(':', $key)[1], array_merge([], ...array_values($exceptions)));
        $labels = $this->parties->getLabelsByIds($companyId, $partyIds);
        $activeParties = $this->parties->getLabelsByIds($companyId, $partyIds, true);

        $sections = ['money' => [], 'in' => [], 'out' => []];
        foreach ($rows as $key => $unavailable) {
            $parts = explode(':', $key);
            $section = 'money' === $parts[0] ? 'money' : $parts[1];
            if (!isset($sections[$section])) {
                continue;
            }
            $name = 'money' === $section ? ($money[$parts[1]] ?? 'Недоступный счёт ДДС') : ($categories[$parts[2]] ?? 'Недоступная статья');
            $children = [];
            foreach ($exceptions[$key] ?? [] as $exception) {
                $party = explode(':', $exception)[1];
                $label = $labels[$party] ?? 'Недоступный контрагент';
                $children[] = $this->row($exception, $section, $key, $label, isset($activeParties[$party]) ? $unavailable : 'party', $settings, $choices, $plan, $counts);
            }
            usort($children, static fn (BalanceCashRule $a, BalanceCashRule $b): int => [$a->name, $a->key] <=> [$b->name, $b->key]);
            $sections[$section][] = ['row' => $this->row($key, $section, null, $name, $unavailable, $settings, $choices, $plan, $counts), 'children' => $children];
        }
        $table = [];
        foreach ($sections as $section) {
            usort($section, static fn (array $a, array $b): int => [mb_strtolower($a['row']->name), $a['row']->key] <=> [mb_strtolower($b['row']->name), $b['row']->key]);
            foreach ($section as $entry) {
                array_push($table, $entry['row'], ...$entry['children']);
            }
        }

        $offers = [];
        foreach ($this->catalog->marketplaceParties($companyId, $plan['rows']) as $key => $row) {
            $offers[] = new BalanceCashPartyOffer($key, $row['name'], $row['options'][0]);
        }

        return new BalanceCashRules(
            $settings['revision'],
            $plan['profile'],
            count($single),
            $table,
            BalanceCashAccount::listOf($choices),
            $offers,
        );
    }

    /**
     * @param array{rules:array<string,string>,presetKeys?:list<string>} $settings
     * @param Choices $choices
     * @param array{rows:array<string,array{options:list<string>,hint:bool,create:bool}>,suggestions:array<string,string>} $plan
     * @param array<string,int> $counts
     */
    private function row(string $key, string $section, ?string $parent, string $name, ?string $unavailable, array $settings, array $choices, array $plan, array $counts): BalanceCashRule
    {
        $accountId = $settings['rules'][$key] ?? null;
        $use = 'money' === $section ? 'money' : 'counter';
        $row = $plan['rows'][$parent ?? $key] ?? ['options' => [], 'hint' => false, 'create' => false];
        $marketplaces = array_values(array_filter($row['options'], static fn (string $id): bool => in_array($choices['counter'][$id]->code ?? '', CashPostingSettings::MARKETPLACES, true)));

        return new BalanceCashRule(
            $key,
            $section,
            $parent,
            $name,
            $accountId,
            null === $accountId ? 'none' : (in_array($key, $settings['presetKeys'] ?? [], true) ? 'preset' : 'manual'),
            $counts[$key] ?? 0,
            null !== $accountId && !isset($choices[$use][$accountId]) ? 'account' : $unavailable,
            // Денежному счёту подходит любой свободный: список считает экран по несохранённым правкам.
            'money' === $section ? [] : (null === $parent ? array_values(array_diff($row['options'], $marketplaces)) : $row['options']),
            $row['hint'],
            null === $parent ? ($plan['suggestions'][$key] ?? null) : null,
            null === $parent && [] !== $marketplaces,
            null === $parent && $row['create'] && null === $accountId,
        );
    }

    /**
     * Операции, для которых сработало правило, а без него — которые ждут правило статьи.
     *
     * @param array<string,string> $rules
     *
     * @return array<string,int>
     */
    private function counts(string $companyId, string $from, string $currency, array $rules): array
    {
        $counts = [];
        foreach ($this->operations->each($companyId, $from, CashPostingSettings::today()) as $source) {
            if (null !== $source['issue']) {
                continue;
            }
            $used = [];
            if ($source['currency'] === $currency && !($source['beforeOpening'] ?? false)) {
                $used['money:'.$source['accountId']] = true;
            }
            if (null !== $source['targetId'] && ($source['targetCurrency'] ?? null) === $currency && !($source['targetBeforeOpening'] ?? false)) {
                $used['money:'.$source['targetId']] = true;
            }
            if (CashPostingSettings::needsCounter($source, $currency)) {
                foreach (CashPostingSettings::keys($source) as $keys) {
                    $used[CashPostingRules::match($keys, $rules) ?? (string) end($keys)] = true;
                }
            }
            foreach (array_keys($used) as $key) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
