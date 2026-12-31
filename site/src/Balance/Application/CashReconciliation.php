<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Domain\Policy\LedgerAmount;
use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

final readonly class CashReconciliation
{
    public function __construct(private Connection $db, private BalanceAccess $access, private CashPostingSettings $settings, private LedgerQuery $query, private CashFacade $cash)
    {
    }

    /** @phpstan-impure
     * @return array{digest:string,matched:bool,openingOk:bool,manual:bool,outside:int,missing:int,total:int,ready:list<string>,accounts:list<array<string,mixed>>,issues:array<string,string>,date:string,counts:array{unassigned:int,failed:int,processing:int,ready:int,replace:int},exchanges:list<array{source:string,reference:string,date:string,amount:string}>,awaiting:list<string>} */
    public function report(string $companyId, string $date): array
    {
        $to = LedgerAmount::date($date);
        $book = $this->query->book($companyId);
        if (!$book || !$book['initialized'] || $date < $book['start_date'] || $date > CashPostingSettings::today()) {
            throw new BalanceLedgerException('Для сверки выберите дату от начала учета до сегодняшнего дня.');
        }
        $from = LedgerAmount::date($book['start_date']);
        $currency = (string) $book['currency'];
        $settings = $this->settings->read($companyId);
        $choices = $this->settings->choices($companyId);
        $statement = $this->query->statement($companyId, $book['start_date'], $date);
        $ledger = array_column($statement['accounts'], null, 'id');
        $opening = $this->cash->getReportOpeningBalances($companyId, $from, $currency);
        $turnovers = $this->cash->sumTurnoversByAccount($companyId, array_column($opening, 'accountId'), $from, $to);
        $early = $this->cash->sumTurnoversByAccount($companyId, array_column($opening, 'accountId'), $from, $to, true);
        $accountsById = array_column($this->cash->listMoneyAccounts($companyId, false, $currency), null, 'id');
        $openingOk = $matched = true;
        $references = [];
        $accounts = $mapped = [];
        foreach ($opening as $row) {
            $id = $settings['rules']['money:'.$row->accountId] ?? '';
            $opened = $accountsById[$row->accountId]->openingBalanceDate->format('Y-m-d');
            if ($opened > $date) {
                continue;
            }
            $atStart = $opened > $book['start_date'] ? '0.00' : $row->openingBalance;
            $reference = null;
            if ($opened > $book['start_date'] && 0 !== bccomp($row->openingBalance, '0', 2)) {
                $reference = 'Ввод ДДС '.$row->accountId;
                $references[$reference] = [$id, $opened, $row->openingBalance];
            }
            $turnover = $turnovers[$row->accountId] ?? ['inflow' => '0', 'outflow' => '0'];
            $expected = bcadd($row->openingBalance, bcsub($turnover['inflow'], $turnover['outflow'], 2), 2);
            if (isset($early[$row->accountId])) {
                $ignore = $early[$row->accountId];
                $expected = bcsub($expected, bcsub($ignore['inflow'], $ignore['outflow'], 2), 2);
            }
            $actual = $initial = $difference = null;
            if (isset($choices['money'][$id], $ledger[$id])) {
                $mapped[] = $id;
                $initial = LedgerAmount::decimal($ledger[$id]['opening'], $currency);
                $actual = LedgerAmount::decimal($ledger[$id]['closing'], $currency);
                $difference = bcsub($actual, $expected, 2);
            }
            $openingOk = $openingOk && null !== $initial && 0 === bccomp($initial, $atStart, 2);
            $matched = $matched && null !== $difference && 0 === bccomp($difference, '0', 2);
            $accounts[] = ['name' => $row->accountName, 'opening' => $atStart, 'reference' => $reference, 'opened' => $opened, 'entry' => $row->openingBalance] + compact('initial', 'expected', 'actual', 'difference');
        }
        $articles = array_column($this->query->articles($companyId), 'code', 'id');
        foreach ($ledger as $id => $account) {
            if (in_array($id, $mapped, true) || !in_array($articles[$account['article_id']] ?? null, CashPostingSettings::MONEY_ARTICLES, true)) {
                continue;
            }
            if ('0' === $account['opening'] && '0' === $account['closing']) {
                continue;
            }
            $openingOk = $openingOk && '0' === $account['opening'];
            $matched = false;
            $accounts[] = [
                'name' => $account['name'], 'opening' => null, 'expected' => null, 'difference' => null,
                'initial' => LedgerAmount::decimal($account['opening'], $currency), 'actual' => LedgerAmount::decimal($account['closing'], $currency),
            ];
        }
        $manualRows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT o.reason,o.operation_date,l.account_id,l.direction,l.amount FROM balance_operations o JOIN balance_operation_lines l ON o.company_id=l.company_id AND o.id=l.operation_id
            WHERE o.company_id=? AND o.status='posted' AND o.kind NOT IN ('opening','reversal') AND o.request_key NOT LIKE 'cash:%'
            AND o.operation_date<=? AND l.account_id IN (?)
            AND NOT EXISTS (SELECT 1 FROM balance_operations r WHERE r.company_id=o.company_id AND r.original_operation_id=o.id AND r.status='posted' AND r.operation_date<=?)
            ORDER BY o.id,l.account_id
            SQL, [$companyId, $date, $mapped, $date], [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING]);
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$companyId, $date, $book['version'], $settings['revision'], $accounts, $manualRows], \JSON_THROW_ON_ERROR));
        $missing = $total = $linked = 0;
        // Разбивка для показа: в контрольную сумму и `matched` не входит.
        $counts = ['unassigned' => 0, 'failed' => 0, 'processing' => 0, 'ready' => 0, 'replace' => 0];
        $exchanges = $documentIds = [];
        $issues = $ready = $retry = $exchange = [];
        $closed = $this->db->fetchOne('SELECT MAX(month) FROM balance_periods WHERE company_id=? AND is_closed=true', [$companyId]);
        $closedThrough = $closed ? LedgerAmount::date($closed)->format('Y-m-t') : '';
        $outside = 0;
        $last = null;
        // При удалении или переносе за границу отчёта сама операция уже не попадёт в выборку ДДС.
        $unresolved = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT s.source_id,s.document_id,s.failure,s.due,o.operation_date FROM balance_cash_sources s
            JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id
            WHERE s.company_id=? AND o.operation_date<=? AND (s.failure IS NOT NULL OR s.due IS NOT NULL)
            ORDER BY s.source_id
            SQL, [$companyId, $date]);
        do {
            $batch = $this->cash->balanceSourcesAfter($companyId, $book['start_date'], $date, $last, 500);
            $last = end($batch) ?: null;
            $states = $this->query->cashStates($companyId, array_column($batch, 'id'));
            foreach ($batch as $source) {
                $id = $source['id'];
                $targetCurrency = $source['targetCurrency'] ?? null;
                $sourceInBook = $source['currency'] === $currency && !($source['beforeOpening'] ?? false);
                $targetInBook = $targetCurrency === $currency && !($source['targetBeforeOpening'] ?? false);
                if (!$sourceInBook && !$targetInBook) {
                    ++$outside;
                    continue;
                }
                if (isset($unresolved[$id]) && (($source['beforeOpening'] ?? false) || ($source['targetBeforeOpening'] ?? false))) {
                    // Прежний перевод требует сторно до проверки оставшейся стороны.
                    continue;
                }
                ++$total;
                $unassigned = [] !== CashPostingSettings::unassigned($source, $currency, $settings['rules'], $choices);
                $counts['unassigned'] += $unassigned ? 1 : 0;
                if (isset($source['targetAmount'], $source['targetId']) && $sourceInBook !== $targetInBook && !isset($states[$id]['document_id'])) {
                    $incoming = $targetInBook;
                    $cashId = $incoming ? $source['targetId'] : $source['accountId'];
                    $ref = ($targetCurrency === $source['currency'] ? 'Перевод ДДС ' : 'Обмен ДДС ').$id;
                    $references[$ref] = [$settings['rules']['money:'.$cashId] ?? '', $source['date'], $incoming ? $source['targetAmount'] : '-'.$source['amount']];
                    $exchange[$ref] = $id;
                    $exchanges[$ref] = ['source' => $id, 'reference' => $ref, 'date' => $source['date'], 'amount' => $references[$ref][2]];
                    hash_update($hash, json_encode([$source, $states[$id] ?? null], \JSON_THROW_ON_ERROR));
                    continue;
                }
                unset($unresolved[$id]);
                $state = $states[$id] ?? null;
                if (isset($state['document_id'])) {
                    ++$linked;
                    $documentIds[$id] = true;
                }
                if (!$unassigned && isset($state['due'])) {
                    ++$counts['processing'];
                } elseif (!$unassigned && isset($state['failure']) && [] === CashPostingSettings::unlinked($source, $currency, $settings['rules'], $choices)) {
                    ++$counts['failed'];
                }
                $issue = null;
                try {
                    $lines = CashPostingSettings::preview($source, $currency, $settings['rules'], $choices);
                    $fingerprint = ProcessCashPostingAction::fingerprint($source['date'], $lines);
                    if (isset($state['due'])) {
                        $issue = 'Ожидает обработки';
                    } elseif ($fingerprint !== ($state['fingerprint'] ?? null) || isset($state['failure'])) {
                        $issue = $state['failure'] ?? (isset($state['document_id']) ? 'Заменить проводку' : 'Создать проводку');
                        if ($source['date'] <= $closedThrough || ($state['operation_date'] ?? $source['date']) <= $closedThrough) {
                            $issue = 'Период закрыт. Проверьте дату платежа.';
                        } elseif (isset($state['failure'])) {
                            ++$counts['ready'];
                            if (count($retry) < 100) {
                                $retry[] = $id;
                            }
                        } else {
                            ++$counts['ready'];
                            if (count($ready) < 100) {
                                $ready[] = $id;
                            }
                        }
                    }
                } catch (BalanceLedgerException $e) {
                    $issue = $e->getMessage();
                }
                hash_update($hash, json_encode([$source, $state, $issue], \JSON_THROW_ON_ERROR));
                if (null !== $issue) {
                    ++$missing;
                    if (count($issues) < 100) {
                        $issues[$id] = $source['date'].' · '.$issue;
                    }
                }
            }
        } while (500 === count($batch));
        foreach ($unresolved as $id => $state) {
            ++$total;
            ++$missing;
            hash_update($hash, json_encode([$id, $state], \JSON_THROW_ON_ERROR));
            if (count($issues) < 100) {
                $issues[$id] = $state['operation_date'].' · '.($state['failure'] ?? 'Ожидает исправления');
            }
            $documentIds[$id] = true;
            ++$counts[null === $state['due'] ? 'failed' : 'processing'];
            if (null === $state['due'] && $state['operation_date'] > $closedThrough) {
                ++$counts['ready'];
                if (count($retry) < 100) {
                    $retry[] = $id;
                }
            }
        }
        $ready = array_slice(array_merge($ready, $retry), 0, 100);
        $counts['replace'] = count(array_intersect_key(array_flip($ready), $documentIds));
        $manual = false;
        foreach ($manualRows as $line) {
            $ref = $line['reason'];
            $amount = LedgerAmount::decimal(('increase' === $line['direction'] ? '' : '-').$line['amount'], $currency);
            if (isset($references[$ref]) && [$line['account_id'], $line['operation_date']] === array_slice($references[$ref], 0, 2) && 0 === bccomp($amount, $references[$ref][2], 2)) {
                unset($references[$ref]);
            } else {
                $manual = true;
            }
        }
        foreach ($references as $ref => $expectedLine) {
            $matched = false;
            if (isset($exchange[$ref])) {
                ++$missing;
                $issues[$exchange[$ref]] = $expectedLine[1].' · Проведите вручную сумму '.$expectedLine[2].' с основанием «'.$ref.'»';
            }
        }
        $documents = (int) $this->db->fetchOne('SELECT COUNT(*) FROM balance_cash_sources s JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id WHERE s.company_id=? AND o.operation_date<=?', [$companyId, $date]);
        $matched = $matched && $openingOk && 0 === $missing && $documents === $linked;
        $digest = hash_final($hash);

        return compact('outside', 'date', 'accounts', 'total', 'missing', 'matched', 'openingOk', 'manual', 'issues', 'ready', 'digest', 'counts') + ['exchanges' => array_values(array_intersect_key($exchanges, $references)), 'awaiting' => array_keys($references)];
    }

    public function apply(string $companyId, string $actor, string $date, string $digest): int
    {
        return $this->db->transactional(function () use ($companyId, $actor, $date, $digest): int {
            $this->access->lockForMutation($companyId, $actor, 'manage');
            $book = $this->db->fetchAssociative('SELECT id FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId]);
            if (!$book || $actor !== $this->settings->read($companyId)['owner']) {
                throw new BalanceLedgerException('Включите проведение от своего имени.');
            }
            $report = $this->report($companyId, $date);
            if (!hash_equals($report['digest'], $digest)) {
                throw new BalanceLedgerException('Данные изменились. Повторите сверку.', 409);
            }
            if (!$report['openingOk'] || $report['manual']) {
                throw new BalanceLedgerException('Проверьте начальные остатки и ручные проводки по денежным счетам.');
            }
            $ids = $report['ready'];
            if ([] === $ids) {
                return 0;
            }
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO balance_cash_sources (company_id,source_id,due)
                SELECT ?,id::uuid,clock_timestamp() FROM jsonb_array_elements_text(?::jsonb) AS src(id)
                ON CONFLICT(company_id,source_id) DO UPDATE SET due=clock_timestamp()
                SQL, [$companyId, json_encode($ids, \JSON_THROW_ON_ERROR)]);
            $this->db->insert('balance_audit_events', [
                'id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'book', 'object_id' => $book['id'],
                'author_id' => $actor, 'action' => 'cash_history', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'changes' => json_encode(['through' => $date, 'sources' => $ids, 'digest' => $digest], \JSON_THROW_ON_ERROR),
            ]);

            return count($ids);
        });
    }
}
