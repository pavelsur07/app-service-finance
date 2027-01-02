<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Facade\CashFacade;
use App\Company\Enum\BusinessProfile;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Finance\Enum\PLCategoryType;
use App\Finance\Enum\PLDocumentSource;
use App\Finance\Facade\PLCategoryFacade;

final readonly class CashPresetCatalog
{
    /** Юрлица площадок. Ozon — docs.ozon.ru, ООО «РВБ» (Wildberries) — декларация на digital.mchs.gov.ru. */
    private const array MARKETPLACE_INNS = ['7704217370' => 'ACC_AR_OZON', '9714053621' => 'ACC_AR_WB'];

    public function __construct(private CompanyFacade $companies, private CashFacade $cash, private CashPreset $preset, private CashPostingSettings $settings, private LedgerQuery $query, private PLCategoryFacade $categories, private CounterpartyFacade $parties)
    {
    }

    /**
     * @param string|null $currency валюта, пока книга не настроена; иначе — валюта книги
     *
     * @return array{profile:string,version:int,rows:array<string,array{name:string,options:list<string>,hint:bool,create:bool}>,suggestions:array<string,string>}
     */
    public function build(string $companyId, ?string $currency = null): array
    {
        if (null === $currency) {
            $book = $this->query->book($companyId);
            if (!$book || !$book['currency'] || !$book['start_date']) {
                throw new BalanceLedgerException('Сначала настройте книгу.');
            }
            $currency = (string) $book['currency'];
        }
        $profile = $this->companies->getBusinessProfile($companyId);
        $template = $this->preset->read($profile)['rules'];
        $choices = $this->settings->choices($companyId);
        $rules = $this->settings->read($companyId)['rules'];
        $accrued = $this->accrualAccounts($companyId, $profile, $rules);
        $counters = array_column($choices['counter'], 'id', 'code');
        $money = array_column($choices['money'], 'id', 'code');
        $existing = array_column($this->query->accounts($companyId), 'id', 'code');
        $available = array_values(array_diff(array_keys($choices['money']), $rules));
        $accounts = $this->cash->listMoneyAccounts($companyId, true, $currency);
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
                // Рекомендуем только первый счёт шаблона: замена другим разведёт оплату и начисление. Поступления
                // маркетплейса не предлагаем: выплата площадки ушла бы в авансы покупателей.
                $recommended = $known ? ($counters[$template[$code][0] ?? ''] ?? null) : null;
                if ($known && array_key_exists((string) $code, $accrued)) {
                    $recommended = in_array($accrued[$code], $options, true) ? $accrued[$code] : null;
                } elseif ($recommended !== ($options[0] ?? null)) {
                    $recommended = null;
                }
                if (!isset($rules[$key]) && null !== $recommended
                    && !(BusinessProfile::MARKETPLACE === $profile && 'OP_IN_CUSTOMERS' === $code)) {
                    $suggestions[$key] = $recommended;
                }
            }
        }

        return ['profile' => $profile->label(), 'version' => CashPreset::VERSION, 'rows' => $rows, 'suggestions' => $suggestions];
    }

    /**
     * Строки начислений ОПиУ: площадки и статьи, которым шаблон назначает счёт расчётов.
     *
     * @return array{rows:array<string,array{name:string,options:list<string>,hint:bool,create:bool}>,suggestions:array<string,string>}
     */
    public function accruals(string $companyId): array
    {
        $template = $this->preset->read($this->companies->getBusinessProfile($companyId));
        $counters = array_column($this->settings->choices($companyId)['counter'], 'id', 'code');
        $rules = $this->settings->read($companyId)['rules'];
        $paid = $this->paymentAccounts($companyId, $template, $counters, $rules);
        $targets = [];
        foreach ($template['sources'] as $source => $code) {
            $targets['accrual:source:'.$source] = [PLDocumentSource::from($source)->getDisplayName(), $counters[$code] ?? null];
        }
        foreach ($this->categories->getTreeByCompanyId($companyId) as $category) {
            $code = $template['accruals'][$category->code ?? ''] ?? null;
            if (null !== $code && PLCategoryType::LEAF_INPUT === $category->type) {
                $targets['accrual:category:'.$category->id] = [$category->name, array_key_exists($category->code ?? '', $paid) ? $paid[$category->code ?? ''] : ($counters[$code] ?? null)];
            }
        }
        $rows = $suggestions = [];
        foreach ($targets as $key => [$name, $account]) {
            $rows[$key] = ['name' => $name, 'options' => null === $account ? [] : [$account], 'hint' => false, 'create' => false];
            if (null !== $account && !isset($rules[$key])) {
                $suggestions[$key] = $account;
            }
        }

        return compact('rows', 'suggestions');
    }

    /**
     * Счета, которые компания уже выбрала оплатам статей ОПиУ: начисление обязано попасть туда же.
     *
     * @param array{payments:array<string,list<string>>} $template
     * @param array<string,string> $counters
     * @param array<string,string> $rules
     *
     * @return array<string,?string> код статьи ОПиУ => счёт; null — счёт оплаты недоступен, выбирают вручную
     */
    private function paymentAccounts(string $companyId, array $template, array $counters, array $rules): array
    {
        $result = [];
        foreach ($this->cash->postingCategories($companyId) as $category) {
            $payment = $category['code'] ?? '';
            $account = $rules['category:'.(str_contains($payment, '_IN_') ? 'in:' : 'out:').$category['id']] ?? null;
            if (null !== $account) {
                $result += array_fill_keys($template['payments'][$payment] ?? [], in_array($account, $counters, true) ? $account : null);
            }
        }

        return $result;
    }

    /**
     * Обратное: счета, уже выбранные начислениям, — для оплат, которые их закрывают.
     *
     * @param array<string,string> $rules
     *
     * @return array<string,?string> код статьи ДДС => счёт; null — начисления идут на разные счета, выбирают вручную
     */
    private function accrualAccounts(string $companyId, BusinessProfile $profile, array $rules): array
    {
        $chosen = [];
        foreach ($this->categories->getTreeByCompanyId($companyId) as $category) {
            $account = $rules['accrual:category:'.$category->id] ?? null;
            if (null !== $account && null !== $category->code) {
                $chosen[$category->code] = $account;
            }
        }
        $result = [];
        foreach ($this->preset->read($profile)['payments'] as $payment => $accruals) {
            $accounts = array_unique(array_intersect_key($chosen, array_flip($accruals)));
            if ([] !== $accounts) {
                $result[$payment] = 1 === count($accounts) ? reset($accounts) : null;
            }
        }

        return $result;
    }

    /**
     * Исключения для выплат площадок: контрагент узнаётся по ИНН, счёт — расчёты с этой площадкой.
     *
     * @param array<string,array{name:string,options:list<string>,hint:bool,create:bool}> $rows строки `build()`
     *
     * @return array<string,array{name:string,options:list<string>,hint:bool,create:bool}> без уже заданных правил
     */
    public function marketplaceParties(string $companyId, array $rows): array
    {
        $counters = array_column($this->settings->choices($companyId)['counter'], 'id', 'code');
        $rules = $this->settings->read($companyId)['rules'];
        $parties = $this->parties->activeByInns($companyId, array_map(strval(...), array_keys(self::MARKETPLACE_INNS)));
        $result = [];
        foreach ($rows as $key => $row) {
            if (!str_starts_with($key, 'category:in:')) {
                continue;
            }
            foreach ($parties as $id => $party) {
                $account = $counters[self::MARKETPLACE_INNS[$party['inn']]] ?? null;
                $exception = 'party:'.$id.':'.substr($key, strlen('category:'));
                if (null !== $account && in_array($account, $row['options'], true) && !isset($rules[$exception])) {
                    $result[$exception] = ['name' => $row['name'].' · '.$party['name'], 'options' => [$account], 'hint' => false, 'create' => false];
                }
            }
        }

        return $result;
    }

    /** @return list<string> коды счетов расчётов, которые обязаны пережить минус */
    public function settlementCodes(string $companyId): array
    {
        $template = $this->preset->read($this->companies->getBusinessProfile($companyId));

        return array_values(array_unique(array_diff(array_filter([...array_values($template['accruals']), ...array_values($template['sources'])]), ['ACC_FIXED_ASSETS'])));
    }
}
