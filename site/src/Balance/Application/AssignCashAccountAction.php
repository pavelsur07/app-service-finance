<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Api\Request\BalanceCashAssignRequest;
use App\Balance\Api\Response\BalanceCashAssigned;
use App\Balance\Domain\Policy\CashPostingRules;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use Doctrine\DBAL\Connection;

/** Назначает счёт операциям группы «Разбора» или убирает назначение. */
final readonly class AssignCashAccountAction
{
    public function __construct(private Connection $db, private LedgerQuery $query, private CashPostingSettings $settings, private CashOperations $operations)
    {
    }

    public function __invoke(string $companyId, string $actor, BalanceCashAssignRequest $request): BalanceCashAssigned
    {
        if ('operation' !== $request->scope && (null === $request->categoryId || ('party' === $request->scope && null === $request->partyId))) {
            throw new BalanceLedgerException('Укажите статью и контрагента операции в ДДС или назначьте счёт только этим операциям.');
        }
        $rules = $this->settings->read($companyId)['rules'];
        $changes = [];
        foreach ($request->sourceIds as $id) {
            foreach (CashPostingRules::keys($id, $request->inflow, $request->categoryId, $request->partyId) as $key) {
                if (CashPostingRules::level($key) === $request->scope) {
                    $changes[$key] = $request->accountId ?? '';
                }
            }
        }
        if (null === $request->accountId) {
            $this->settings->save($companyId, $actor, $request->revision, $changes, sources: $request->sourceIds);

            return $this->result($companyId, [], false);
        }
        // Более точное правило с недоступным счётом перекрыло бы новое.
        $counter = $this->settings->choices($companyId)['counter'];
        $obsolete = [];
        foreach ($rules as $key => $account) {
            if (!isset($counter[$account]) && CashPostingRules::overrides($key, (string) array_key_first($changes))) {
                $obsolete[$key] = '';
            }
        }
        $undoable = [] === $obsolete && [] === array_intersect_key($changes, $rules);
        $affected = 'operation' === $request->scope ? $request->sourceIds : $this->waiting($companyId, $rules, $changes);

        return $this->db->transactional(function () use ($companyId, $actor, $request, $changes, $obsolete, $affected, $undoable): BalanceCashAssigned {
            $this->settings->save($companyId, $actor, $request->revision, $changes + $obsolete, sources: $request->sourceIds);

            return $this->result($companyId, $affected, $undoable);
        });
    }

    /**
     * Операции без счёта, которым подойдёт новое правило контрагента или статьи.
     *
     * @param array<string,string> $rules
     * @param array<string,string> $changes
     *
     * @return list<string>
     */
    private function waiting(string $companyId, array $rules, array $changes): array
    {
        return $this->query->snapshot(function () use ($companyId, $rules, $changes): array {
            $book = $this->query->book($companyId) ?? throw new BalanceLedgerException('Книга не настроена.');
            $choices = $this->settings->choices($companyId);
            $ids = [];
            foreach ($this->operations->each($companyId, (string) $book['start_date'], CashPostingSettings::today()) as $source) {
                $keys = CashPostingSettings::keys($source);
                foreach (array_keys(CashPostingSettings::unassigned($source, (string) $book['currency'], $rules, $choices)) as $index) {
                    if (null !== CashPostingRules::match($keys[$index], $changes)) {
                        $ids[] = $source['id'];
                        break;
                    }
                }
            }

            return $ids;
        });
    }

    /** @param list<string> $affected */
    private function result(string $companyId, array $affected, bool $undoable): BalanceCashAssigned
    {
        $queued = 0;
        foreach (array_chunk($affected, 5000) as $ids) {
            $queued += count(array_filter($this->query->cashStates($companyId, $ids), static fn (array $state): bool => null !== $state['due']));
        }
        $settings = $this->settings->read($companyId);

        return new BalanceCashAssigned($settings['revision'], null !== $settings['owner'], $queued, count($affected) - $queued, $undoable && null === $settings['owner']);
    }
}
