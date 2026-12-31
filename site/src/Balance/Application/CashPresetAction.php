<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Application\DTO\BalancePostingAccount;
use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Cash\Facade\CashFacade;

final readonly class CashPresetAction
{
    public function __construct(private CashPresetCatalog $catalog, private CashPostingSettings $settings, private CashFacade $cash, private LedgerQuery $query)
    {
    }

    /**
     * @param array<string,string> $changes
     *
     * @return array<string,mixed>
     */
    public function preview(string $companyId, array $changes): array
    {
        $plan = $this->catalog->build($companyId);
        $book = $this->query->book($companyId) ?? throw new BalanceLedgerException('Книга не настроена.');
        $currency = $book['currency'];
        $today = CashPostingSettings::today();
        $settings = $this->settings->read($companyId);
        $choices = $this->settings->choices($companyId);
        $rules = $settings['rules'];
        $assignments = [];
        foreach ($changes as $key => $target) {
            $row = $plan['rows'][$key] ?? null;
            if (!$row || isset($rules[$key])) {
                throw new BalanceLedgerException('Список правил изменился. Обновите предложения.', 409);
            }
            $money = str_starts_with($key, 'money:');
            if ($money && 'create' === $target) {
                if (!$row['create']) {
                    throw new BalanceLedgerException(sprintf('Для «%s» уже создан счёт. Выберите его или восстановите из архива.', $row['name']));
                }
                $target = $key;
                $choices['money'][$target] = new BalancePostingAccount($target, '', $row['name'], 'Новый счёт', true);
            } elseif (!in_array($target, $row['options'], true)) {
                throw new BalanceLedgerException('Назначение недоступно для этого профиля.');
            }
            $account = $choices[$money ? 'money' : 'counter'][$target];
            if (!$money && in_array($account->code, ['ACC_AR_WB', 'ACC_AR_OZON'], true)) {
                throw new BalanceLedgerException('Для выплат Wildberries и Ozon добавьте исключение для контрагента.');
            }
            if ($money && in_array($target, $rules, true)) {
                throw new BalanceLedgerException('Каждому денежному счёту нужен отдельный счёт баланса.');
            }
            $rules[$key] = $target;
            $assignments[$key] = $account->label();
        }

        $hash = hash_init('sha256');
        $ledger = array_column($this->query->statement($companyId, min($book['start_date'], $today), $today)['accounts'], null, 'id');
        $closed = '';
        foreach ($this->query->periods($companyId) as $period) {
            if ($period['is_closed']) {
                $closed = LedgerAmount::date($period['month'])->format('Y-m-t');
                break;
            }
        }
        $openings = [];
        $start = LedgerAmount::date($book['start_date']);
        $accounts = array_column($this->cash->listMoneyAccounts($companyId, false, $currency), null, 'id');
        foreach ($this->cash->getReportOpeningBalances($companyId, $start, $currency) as $opening) {
            if ($accounts[$opening->accountId]->openingBalanceDate->format('Y-m-d') > $book['start_date']) {
                continue;
            }
            $id = $rules['money:'.$opening->accountId] ?? '';
            $actual = LedgerAmount::decimal($ledger[$id]['opening'] ?? '0', $currency);
            if ('' === $id || 0 !== bccomp($opening->openingBalance, $actual, 2)) {
                $openings[] = ['name' => $opening->accountName, 'cash' => $opening->openingBalance, 'book' => '' === $id ? null : $actual];
            }
        }
        hash_update($hash, json_encode([$companyId, $settings['revision'], $plan, $changes, $assignments, $book, $closed, $ledger, $openings, $today], \JSON_THROW_ON_ERROR));
        $outside = $ready = $missing = $posted = $transfers = 0;
        $inflow = $outflow = '0.00';
        $effects = $issues = [];
        $last = null;
        do {
            $batch = $this->cash->balanceSourcesAfter($companyId, $book['start_date'], $today, $last, 500);
            $last = end($batch) ?: null;
            $states = $this->query->cashStates($companyId, array_column($batch, 'id'));
            foreach ($batch as $source) {
                $id = $source['id'];
                $state = $states[$id] ?? null;
                hash_update($hash, json_encode([$source, $state], \JSON_THROW_ON_ERROR));
                $inBook = $source['currency'] === $currency && !($source['beforeOpening'] ?? false);
                $targetInBook = ($source['targetCurrency'] ?? null) === $currency && !($source['targetBeforeOpening'] ?? false);
                if (!$inBook && !$targetInBook) {
                    ++$outside;
                    continue;
                }
                try {
                    $lines = CashPostingSettings::preview($source, $currency, $rules, $choices);
                    if (isset($state['document_id'])) {
                        if (isset($state['failure']) || $state['fingerprint'] !== ProcessCashPostingAction::fingerprint($source['date'], $lines)) {
                            throw new BalanceLedgerException('Проверьте ранее проведённый документ.');
                        }
                        ++$posted;
                        continue;
                    }
                    if ($source['date'] <= $closed) {
                        throw new BalanceLedgerException('Период закрыт.');
                    }
                } catch (BalanceLedgerException $e) {
                    ++$missing;
                    if (count($issues) < 20) {
                        $issues[$id] = $source['date'].' · '.$e->getMessage();
                    }
                    continue;
                }
                ++$ready;
                if (null !== $source['targetId']) {
                    ++$transfers;
                } elseif ($source['inflow']) {
                    $inflow = bcadd($inflow, $source['amount'], 2);
                } else {
                    $outflow = bcadd($outflow, $source['amount'], 2);
                }
                foreach ($lines as $line) {
                    $account = $line['accountId'];
                    $amount = ('increase' === $line['direction'] ? '' : '-').$line['amount'];
                    $before = LedgerAmount::decimal($ledger[$account]['closing'] ?? '0', $currency);
                    $delta = bcadd($effects[$account]['delta'] ?? '0', $amount, 2);
                    $after = bcadd($before, $delta, 2);
                    $negative = ($effects[$account]['negative'] ?? false) || bccomp($after, '0', 2) < 0;
                    $label = ($choices['money'][$account] ?? $choices['counter'][$account])->label();
                    $effects[$account] = compact('label', 'before', 'delta', 'after', 'negative');
                }
            }
        } while (500 === count($batch));
        $digest = hash_final($hash);

        return compact('outside', 'digest', 'changes', 'assignments', 'openings', 'ready', 'posted', 'missing', 'transfers', 'inflow', 'outflow', 'effects', 'issues');
    }

    /** @param array<string,string> $changes */
    public function apply(string $companyId, string $actor, int $revision, array $changes, string $digest): int
    {
        if (!hash_equals($this->preview($companyId, $changes)['digest'], $digest)) {
            throw new BalanceLedgerException('Данные изменились. Повторите предпросмотр.', 409);
        }

        return $this->settings->save($companyId, $actor, $revision, $changes, batch: 'apply');
    }

    public function undo(string $companyId, string $actor, int $revision): int
    {
        return $this->settings->save($companyId, $actor, $revision, [], batch: 'undo');
    }
}
