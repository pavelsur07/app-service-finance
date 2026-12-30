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

    /** @return array{digest:string,matched:bool,openingOk:bool,manual:bool,missing:int,total:int,ready:list<string>,accounts:list<array<string,mixed>>,issues:array<string,string>,date:string} */
    public function report(string $companyId, string $date): array
    {
        $to = LedgerAmount::date($date);
        $book = $this->query->book($companyId);
        if (!$book || !$book['initialized'] || $date < $book['start_date'] || $date > CashPostingSettings::today()) {
            throw new BalanceLedgerException('Для сверки выберите дату от начала учета до сегодняшнего дня.');
        }
        $from = LedgerAmount::date($book['start_date']);
        $currency = $book['currency'];
        $settings = $this->settings->read($companyId);
        $choices = $this->settings->choices($companyId);
        $statement = $this->query->statement($companyId, $book['start_date'], $date);
        $ledger = array_column($statement['accounts'], null, 'id');
        $opening = $this->cash->getReportOpeningBalances($companyId, $from, $currency);
        $turnovers = $this->cash->sumTurnoversByAccount($companyId, array_column($opening, 'accountId'), $from, $to);
        $openingOk = $matched = true;
        $accounts = $mapped = [];
        foreach ($opening as $row) {
            $id = $settings['rules']['money:'.$row->accountId] ?? '';
            $turnover = $turnovers[$row->accountId] ?? ['inflow' => '0', 'outflow' => '0'];
            $expected = bcadd($row->openingBalance, bcsub($turnover['inflow'], $turnover['outflow'], 2), 2);
            $actual = $initial = $difference = null;
            if (isset($choices['money'][$id], $ledger[$id])) {
                $mapped[] = $id;
                $initial = LedgerAmount::decimal($ledger[$id]['opening'], $currency);
                $actual = LedgerAmount::decimal($ledger[$id]['closing'], $currency);
                $difference = bcsub($actual, $expected, 2);
            }
            $openingOk = $openingOk && null !== $initial && 0 === bccomp($initial, $row->openingBalance, 2);
            $matched = $matched && null !== $difference && 0 === bccomp($difference, '0', 2);
            $accounts[] = ['name' => $row->accountName, 'opening' => $row->openingBalance] + compact('initial', 'expected', 'actual', 'difference');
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
        $manual = (bool) $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM balance_operations o JOIN balance_operation_lines l ON o.company_id=l.company_id AND o.id=l.operation_id
            WHERE o.company_id=? AND o.status='posted' AND o.kind NOT IN ('opening','reversal') AND o.request_key NOT LIKE 'cash:%'
            AND o.operation_date<=? AND l.account_id IN (?)
            AND NOT EXISTS (SELECT 1 FROM balance_operations r WHERE r.company_id=o.company_id AND r.original_operation_id=o.id AND r.status='posted' AND r.operation_date<=?)
            LIMIT 1
            SQL, [$companyId, $date, $mapped, $date], [ParameterType::STRING, ParameterType::STRING, ArrayParameterType::STRING, ParameterType::STRING]);
        $hash = hash_init('sha256');
        hash_update($hash, json_encode([$companyId, $date, $book['version'], $settings['revision'], $accounts, $manual], \JSON_THROW_ON_ERROR));
        $missing = $total = $linked = 0;
        $issues = $ready = [];
        // При удалении или переносе за границу отчёта сама операция уже не попадёт в выборку ДДС.
        $unresolved = $this->db->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT s.source_id,s.document_id,s.failure,s.due,o.operation_date FROM balance_cash_sources s
            JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id
            WHERE s.company_id=? AND o.operation_date<=? AND (s.failure IS NOT NULL OR s.due IS NOT NULL)
            ORDER BY s.source_id
            SQL, [$companyId, $date]);
        do {
            $batch = $this->cash->balanceSources($companyId, $book['start_date'], $date, null, 500, $total);
            $states = $this->query->cashStates($companyId, array_column($batch, 'id'));
            foreach ($batch as $source) {
                ++$total;
                $id = $source['id'];
                unset($unresolved[$id]);
                $state = $states[$id] ?? null;
                if (isset($state['document_id'])) {
                    ++$linked;
                }
                $issue = null;
                try {
                    $lines = CashPostingSettings::preview($source, $currency, $settings['rules'], $choices);
                    $fingerprint = ProcessCashPostingAction::fingerprint($source['date'], $lines);
                    if (isset($state['due'])) {
                        $issue = 'Ожидает обработки';
                    } elseif ($fingerprint !== ($state['fingerprint'] ?? null) || isset($state['failure'])) {
                        $issue = $state['failure'] ?? (isset($state['document_id']) ? 'Заменить проводку' : 'Создать проводку');
                        if (count($ready) < 100) {
                            $ready[] = $id;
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
            if (null === $state['due'] && count($ready) < 100) {
                $ready[] = $id;
            }
        }
        $documents = (int) $this->db->fetchOne('SELECT COUNT(*) FROM balance_cash_sources s JOIN balance_operations o ON o.company_id=s.company_id AND o.id=s.document_id WHERE s.company_id=? AND o.operation_date<=?', [$companyId, $date]);
        $matched = $matched && $openingOk && 0 === $missing && $documents === $linked;
        $digest = hash_final($hash);

        return compact('date', 'accounts', 'total', 'missing', 'matched', 'openingOk', 'manual', 'issues', 'ready', 'digest');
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
