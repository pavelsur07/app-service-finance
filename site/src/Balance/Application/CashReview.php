<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Response\BalanceCashAccount;
use App\Balance\Api\Response\BalanceCashActiveRule;
use App\Balance\Api\Response\BalanceCashGroup;
use App\Balance\Api\Response\BalanceCashGroupOperation;
use App\Balance\Api\Response\BalanceCashState;
use App\Balance\Api\Response\BalanceCashUnlinked;
use App\Balance\Api\Response\BalanceCashView;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Application\DTO\BalanceSourceSummary;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CounterpartyFacade;
use Symfony\Component\Intl\Currencies;

/**
 * Вкладка «Разбор»: операции без счёта баланса, похожие вместе. Один проход операций, без записи.
 *
 * @phpstan-type Operation array{id:string,date:string,accountId:string,amount:string}
 * @phpstan-type Group array{inflow:bool,categoryId:?string,partyId:?string,count:int,amount:string,last:string,broken:array<string,true>,operations:list<Operation>}
 */
final readonly class CashReview
{
    public const int GROUPS = 50;
    /** Столько операций принимает одно назначение. */
    public const int OPERATIONS = 100;

    public function __construct(
        private LedgerQuery $query,
        private CashPostingSettings $settings,
        private CashPresetCatalog $catalog,
        private CashOperations $operations,
        private CashFacade $cash,
        private CounterpartyFacade $parties,
    ) {
    }

    /** @param int $limit сколько групп показать */
    public function view(string $companyId, string $actor, int $limit = self::GROUPS): BalanceCashView
    {
        return $this->query->snapshot(fn (): BalanceCashView => $this->build($companyId, $actor, max(1, $limit)));
    }

    private function build(string $companyId, string $actor, int $limit): BalanceCashView
    {
        $book = $this->query->book($companyId);
        if (!$book || !$book['start_date'] || !$book['currency']) {
            throw new BalanceLedgerException('Сначала выберите дату начала учета и валюту.');
        }
        $currency = (string) $book['currency'];
        $settings = $this->settings->read($companyId);
        $rules = $settings['rules'];
        $choices = $this->settings->choices($companyId);
        $plan = $this->catalog->build($companyId);
        $today = CashPostingSettings::today();
        $failures = array_fill_keys($this->query->cashFailures($companyId), true);

        /** @var array<string, Group> $groups */
        $groups = [];
        $articles = $waiting = $active = [];
        $total = 0;
        foreach ($this->operations->each($companyId, (string) $book['start_date'], $today) as $source) {
            foreach ($unlinked = CashPostingSettings::unlinked($source, $currency, $rules, $choices) as $accountId) {
                $waiting[$accountId] = ($waiting[$accountId] ?? 0) + 1;
            }
            $missing = CashPostingSettings::unassigned($source, $currency, $rules, $choices);
            if ([] !== $missing || [] !== $unlinked) {
                unset($failures[$source['id']]);
            }
            $total += [] === $missing ? 0 : 1;
            foreach (CashPostingSettings::needsCounter($source, $currency) ? CashPostingSettings::keys($source) : [] as $index => $keys) {
                $rule = array_key_exists($index, $missing) ? null : CashPostingRules::match($keys, $rules);
                if (null !== $rule) {
                    $amount = LedgerAmount::signedMinor($source['parts'][$index]['amount'], $currency);
                    $active[$rule] = ['count' => ($active[$rule]['count'] ?? 0) + 1, 'amount' => bcadd($active[$rule]['amount'] ?? '0', $amount, 0)];
                }
            }
            foreach ($missing as $index => $rule) {
                $part = $source['parts'][$index];
                $article = ($source['inflow'] ? 'in:' : 'out:').$part['categoryId'];
                $id = $article.':'.$source['counterpartyId'];
                $amount = LedgerAmount::signedMinor($part['amount'], $currency);
                $groups[$id] ??= ['inflow' => $source['inflow'], 'categoryId' => $part['categoryId'], 'partyId' => $source['counterpartyId'], 'count' => 0, 'amount' => '0', 'last' => '', 'broken' => [], 'operations' => []];
                ++$groups[$id]['count'];
                $groups[$id]['amount'] = bcadd($groups[$id]['amount'], $amount, 0);
                $groups[$id]['last'] = $source['date'];
                $groups[$id]['broken'][null === $rule ? '' : CashPostingRules::level($rule)] = true;
                if (self::OPERATIONS === count($groups[$id]['operations'])) {
                    array_shift($groups[$id]['operations']);
                }
                $groups[$id]['operations'][] = ['id' => $source['id'], 'date' => $source['date'], 'accountId' => $source['accountId'], 'amount' => $amount];
                $articles[$article] = ['count' => ($articles[$article]['count'] ?? 0) + 1, 'amount' => bcadd($articles[$article]['amount'] ?? '0', $amount, 0)];
            }
        }
        uksort($groups, static fn (string $a, string $b): int => [$groups[$b]['last'], $a] <=> [$groups[$a]['last'], $b]);

        return new BalanceCashView(
            new BalanceCashState($settings['revision'], null !== $settings['owner'], $settings['owner'] === $actor, (bool) $book['initialized'], (string) $book['start_date'], $today, $currency, Currencies::getFractionDigits($currency), [] !== ($settings['undo'] ?? [])),
            $total,
            count($groups),
            $this->groups($companyId, array_slice($groups, 0, $limit, true), $articles, $plan),
            $this->unlinked($companyId, $currency, $rules, $choices['money'], $waiting),
            count($failures),
            BalanceCashAccount::listOf($choices),
            $this->activeRules($rules, $choices['counter'], $active),
        );
    }

    /**
     * @param array<string, Group> $groups
     * @param array<string, array{count:int,amount:string}> $articles
     * @param array{rows:array<string,array{options:list<string>,hint:bool}>,suggestions:array<string,string>} $plan
     *
     * @return list<BalanceCashGroup>
     */
    private function groups(string $companyId, array $groups, array $articles, array $plan): array
    {
        if ([] === $groups) {
            return [];
        }
        $shown = array_map(static fn (array $group): array => array_reverse($group['operations']), $groups);
        $summaries = $this->cash->balanceSourceSummaries($companyId, array_values(array_unique(array_column(array_merge(...array_values($shown)), 'id'))));
        $accounts = array_column($this->cash->listMoneyAccounts($companyId, false), 'name', 'id');
        $categories = array_column($this->cash->getCashflowCategoryTree($companyId), 'name', 'id');
        $parties = $this->parties->getLabelsByIds($companyId, array_values(array_filter(array_column($groups, 'partyId'))));
        $closed = $this->query->closedThrough($companyId);

        $result = [];
        foreach ($groups as $id => $group) {
            $article = ($group['inflow'] ? 'in:' : 'out:').$group['categoryId'];
            $row = $plan['rows']['category:'.$article] ?? ['options' => [], 'hint' => false];
            $broken = array_keys($group['broken']);
            $result[] = new BalanceCashGroup(
                $id,
                $group['inflow'],
                $group['categoryId'],
                null === $group['categoryId'] ? null : ($categories[$group['categoryId']] ?? 'Недоступная статья'),
                $group['partyId'],
                null === $group['partyId'] ? null : ($parties[$group['partyId']] ?? 'Недоступный контрагент'),
                $group['count'],
                $group['amount'],
                $articles[$article]['count'],
                $articles[$article]['amount'],
                1 === count($broken) && '' !== $broken[0] ? $broken[0] : null,
                $plan['suggestions']['category:'.$article] ?? null,
                $row['options'],
                $row['hint'],
                array_map(static fn (array $operation): BalanceCashGroupOperation => new BalanceCashGroupOperation(
                    $operation['id'],
                    $operation['date'],
                    $operation['amount'],
                    $accounts[$operation['accountId']] ?? '',
                    ($summaries[$operation['id']] ?? null) instanceof BalanceSourceSummary ? trim((string) $summaries[$operation['id']]->description) : '',
                    $operation['date'] <= $closed,
                ), $shown[$id]),
            );
        }

        return $result;
    }

    /**
     * @param array<string,string> $rules
     * @param array<string,mixed> $counter
     * @param array<string, array{count:int,amount:string}> $active
     *
     * @return list<BalanceCashActiveRule>
     */
    private function activeRules(array $rules, array $counter, array $active): array
    {
        $result = [];
        foreach ($rules as $key => $accountId) {
            if (isset($counter[$accountId]) && !str_starts_with($key, 'money:') && 'operation' !== CashPostingRules::level($key)) {
                $result[] = new BalanceCashActiveRule($key, $accountId, $active[$key]['count'] ?? 0, $active[$key]['amount'] ?? '0');
            }
        }

        return $result;
    }

    /**
     * Действующие счета ДДС без связи; отключённые — пока их ждут операции.
     *
     * @param array<string,string> $rules
     * @param array<string,mixed> $money
     * @param array<string,int> $waiting
     *
     * @return list<BalanceCashUnlinked>
     */
    private function unlinked(string $companyId, string $currency, array $rules, array $money, array $waiting): array
    {
        $active = array_column($this->cash->listMoneyAccounts($companyId, true, $currency), 'id', 'id');
        $result = [];
        foreach ($this->cash->listMoneyAccounts($companyId, false, $currency) as $account) {
            if (!isset($money[$rules['money:'.$account->id] ?? '']) && (isset($active[$account->id]) || isset($waiting[$account->id]))) {
                $result[] = new BalanceCashUnlinked($account->id, $account->name, $waiting[$account->id] ?? 0);
            }
        }
        usort($result, static fn (BalanceCashUnlinked $a, BalanceCashUnlinked $b): int => $b->operations <=> $a->operations);

        return $result;
    }
}
