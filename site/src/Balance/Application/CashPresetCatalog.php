<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CompanyFacade;

final readonly class CashPresetCatalog
{
    public function __construct(private CompanyFacade $companies, private CashFacade $cash, private CashPreset $preset, private CashPostingSettings $settings, private LedgerQuery $query)
    {
    }

    /** @return array{profile:string,version:int,rows:array<string,array{name:string,options:list<string>,hint:bool,create:bool}>,suggestions:array<string,string>} */
    public function build(string $companyId): array
    {
        $book = $this->query->book($companyId);
        if (!$book || !$book['currency'] || !$book['start_date']) {
            throw new BalanceLedgerException('Сначала настройте книгу.');
        }
        $profile = $this->companies->getBusinessProfile($companyId);
        $template = $this->preset->read($profile)['rules'];
        $choices = $this->settings->choices($companyId);
        $rules = $this->settings->read($companyId)['rules'];
        $counters = array_column($choices['counter'], 'id', 'code');
        $money = array_column($choices['money'], 'id', 'code');
        $existing = array_column($this->query->accounts($companyId), 'id', 'code');
        $available = array_values(array_diff(array_keys($choices['money']), $rules));
        $accounts = $this->cash->listMoneyAccounts($companyId, true, $book['currency']);
        $types = array_count_values(array_map(static fn ($account) => $account->type->value, $accounts));
        $rows = $suggestions = [];
        foreach ($accounts as $account) {
            $key = 'money:'.$account->id;
            $type = $account->type->value;
            $code = ['bank' => 'ACC_MAIN_BANK', 'cash' => 'ACC_MAIN_REGISTER'][$type] ?? null;
            $candidate = $money['DDS_'.$account->id] ?? (1 === $types[$type] ? ($money[$code] ?? null) : null);
            if (!isset($rules[$key]) && null !== $candidate && !in_array($candidate, $rules, true)) {
                $suggestions[$key] = $candidate;
            }
            $rows[$key] = ['name' => $account->name, 'options' => $available, 'hint' => false, 'create' => !isset($existing['DDS_'.$account->id])];
        }
        foreach ($this->cash->postingCategories($companyId) as $category) {
            foreach (null === $category['direction'] ? ['INFLOW', 'OUTFLOW'] : [$category['direction']] as $direction) {
                $key = 'category:'.('INFLOW' === $direction ? 'in:' : 'out:').$category['id'];
                $known = isset($template[$category['code'] ?? '']);
                $code = $known ? $category['code'] : $category['hint'];
                $options = [];
                if (null !== $code && str_contains($code, 'INFLOW' === $direction ? '_IN_' : '_OUT_')) {
                    foreach ($template[$code] ?? [] as $target) {
                        if (isset($counters[$target])) {
                            $options[] = $counters[$target];
                        }
                    }
                }
                $rows[$key] = ['name' => $category['name'], 'options' => $options, 'create' => false, 'hint' => !$known && null !== $category['hint']];
                if (!isset($rules[$key]) && 'FIN_IN_OWNER_CONTRIBUTION' === $category['code'] && isset($options[0])) {
                    $suggestions[$key] = $options[0];
                }
            }
        }

        return ['profile' => $profile->label(), 'version' => CashPreset::VERSION, 'rows' => $rows, 'suggestions' => $suggestions];
    }
}
