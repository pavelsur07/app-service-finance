<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Cash\Application\DTO\BankStatementDayInput;
use App\Cash\Application\DTO\BankStatementLineInput;
use App\Cash\Facade\CashFacade;
use App\Company\Facade\CompanyFacade;
use App\OneC\Message\ImportPackage;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ReconcileStatementsAction
{
    public function __construct(private EntityManagerInterface $em, private CashFacade $cash, private CompanyFacade $companies)
    {
    }

    /**
     * @param array<string,mixed> $header
     * @param array<string,array<string,mixed>> $accounts
     * @param iterable<list<mixed>> $parts
     *
     * @return array<string,mixed>
     */
    public function __invoke(ImportPackage $message, array $header, array $accounts, iterable $parts, ?string $log): array
    {
        $db = $this->em->getConnection();
        $connection = $message->connectionId;
        $company = $message->companyId;
        $closed = $this->companies->getFinanceLockBefore($company)?->format('Y-m-d');
        $counts = array_fill_keys(['created', 'updated', 'deactivated', 'restored', 'duplicates', 'errors', 'unlinked', 'skipped', 'missing', 'conflicts', 'stale'], 0);
        $organizations = json_decode($header['organization_guids'], true, flags: \JSON_THROW_ON_ERROR);
        $scopes = array_fill_keys($organizations, $counts);
        $issues = [];
        $blocked = [];
        $part = 0;
        $db->executeStatement('CREATE TEMP TABLE IF NOT EXISTS onec_seen (guid uuid PRIMARY KEY, part int, pos int, payload jsonb) ON COMMIT DROP');
        $db->executeStatement('TRUNCATE pg_temp.onec_seen');
        foreach ($parts as $documents) {
            ++$part;
            $batch = [];
            foreach ($documents as $index => $doc) {
                $bank = \is_string($doc->bank_account_guid ?? null) ? strtolower($doc->bank_account_guid) : '';
                $account = $accounts[$bank] ?? null;
                if (!$doc instanceof \stdClass || !$account || !ImportStatementsAction::valid($doc, $account['organization_guid'], $header['period_from'], $header['period_to'])) {
                    $blocked['*'] = true;
                    ++$counts['errors'];
                    if (\count($issues) < 100) {
                        $code = !\is_bool($doc->posted ?? null) || !\is_bool($doc->deletion_mark ?? null) ? 'unknown_status' : 'invalid_movement';
                        $issues[] = ['part' => $part, 'document' => $index + 1, 'code' => $code];
                    }
                    continue;
                }
                $batch[] = ['guid' => strtolower($doc->guid), 'pos' => $index + 1, 'payload' => MovementDecision::normalize($doc, $account['currency'])];
            }
            $inserted = $db->executeStatement(<<<'SQL'
                INSERT INTO pg_temp.onec_seen SELECT guid, ?, pos, payload
                FROM jsonb_to_recordset(?::jsonb) d(guid uuid, pos int, payload jsonb)
                ON CONFLICT DO NOTHING
                SQL, [$part, json_encode($batch, \JSON_THROW_ON_ERROR)]);
            if ($inserted !== \count($batch)) {
                return ['code' => 'duplicate_movement', 'error' => 'Повтор GUID в выписке.'];
            }
        }
        $db->executeStatement('ANALYZE pg_temp.onec_seen');
        $targets = [];
        foreach ($accounts as $account) {
            if (null === $account['money_account_id']) {
                $blocked[$account['organization_guid']] = true;
                $scopes[$account['organization_guid']]['account_unlinked'] = 1;
            } else {
                $targets[] = $account['money_account_id'];
                $scopes[$account['organization_guid']]['matched'] = ($scopes[$account['organization_guid']]['matched'] ?? 0) + 1;
            }
        }
        sort($targets);
        foreach ($targets as $target) {
            $this->cash->lockStatementImportUntilCommit($company, $target);
        }
        $at = $header['snapshot_at'];
        $cursor = '00000000-0000-0000-0000-000000000000';
        $first = true;
        do {
            $rows = $db->fetchAllAssociative(<<<'SQL'
                SELECT s.guid, s.payload, s.part, s.pos, m.transaction_id, m.organization_guid, m.applied, m.issue,
                       m.snapshot_at, m.fingerprint, m.received,
                       (SELECT max(c.snapshot_at) FROM onec_coverage c WHERE c.connection_id = ?
                          AND c.organization_guid = b.organization_guid AND (s.payload->>'date')::date BETWEEN c.period_from AND c.period_to) AS covered
                FROM pg_temp.onec_seen s
                JOIN onec_bank_account b ON b.connection_id = ? AND b.guid = (s.payload->>'bank')::uuid
                LEFT JOIN onec_movement m ON m.connection_id = b.connection_id AND m.guid = s.guid
                WHERE s.guid >= ? AND (?::boolean OR s.guid > ?) ORDER BY s.guid LIMIT 100
                SQL, [$connection, $connection, $cursor, $first ? 'true' : 'false', $cursor]);
            $first = false;
            if ([] === $rows) {
                break;
            }
            $ids = $days = $changes = $pending = [];
            foreach ($rows as $row) {
                $ids[] = $row['guid'];
                $ids[] = $header['base_id'].':'.$row['guid'];
            }
            $existing = $this->cash->findStatementMovements($company, 'onec', $ids, true);
            foreach ($rows as $row) {
                $cursor = $guid = $row['guid'];
                $external = $header['base_id'].':'.$guid;
                $source = json_decode($row['payload'], true, flags: \JSON_THROW_ON_ERROR);
                $account = $accounts[$source['bank']];
                $org = $account['organization_guid'];
                $current = $existing[$external] ?? $existing[$guid] ?? null;
                $base = json_decode($row['applied'] ?? 'null', true, flags: \JSON_THROW_ON_ERROR);
                $hash = hash('sha256', $row['payload']);
                $sameTime = $at === $row['snapshot_at'];
                $next = $source + ['account' => $account['money_account_id']];
                $code = null;
                $outcome = 'duplicates';
                $save = true;
                if ($row['snapshot_at'] > $at || $row['covered'] > $at) {
                    ++$counts['stale'];
                    ++$scopes[$org]['stale'];
                    continue;
                }
                if ((null !== $row['organization_guid'] && $org !== $row['organization_guid']) || isset($existing[$guid])
                    || (null !== $row['transaction_id'] && $row['transaction_id'] !== ($current['id'] ?? null))) {
                    $code = 'ambiguous_source';
                    $save = null === $row['organization_guid'] || $org === $row['organization_guid'];
                } elseif (($sameTime && ('missing_in_snapshot' === $row['issue'] || $hash !== $row['fingerprint'])) || (!$sameTime && $row['covered'] === $at)) {
                    $code = 'snapshot_collision';
                    $save = false;
                } elseif ($sameTime && null === $row['issue']) {
                    ++$counts['duplicates'];
                    ++$scopes[$org]['duplicates'];
                    continue;
                } elseif (null === $next['account']) {
                    $code = 'account_unlinked';
                } elseif ($source['currency'] !== $account['currency']) {
                    $code = 'currency_mismatch';
                } elseif (null === $current) {
                    if (!$source['active']) {
                        $outcome = 'skipped';
                    } elseif (null !== $closed && $source['date'] < $closed) {
                        $code = 'closed_period';
                    } else {
                        $outcome = 'created';
                        $days[$next['account']][$source['date']][] = new BankStatementLineInput(
                            $external, 'INFLOW' === $source['direction'], $source['amount'], $source['currency'],
                            new \DateTimeImmutable($source['date']), $source['description'] ?? null, $source['party']['inn'] ?? null, $source['party']['name'] ?? null,
                        );
                    }
                } elseif (null !== $current['deleted_at'] && (!str_starts_with((string) $current['delete_reason'], 'onec:') || false !== ($base['active'] ?? null))) {
                    if (empty($base['keep_deleted']) || $hash !== $row['fingerprint']) {
                        $code = 'manual_deletion';
                    } else {
                        $next = $base;
                    }
                } elseif (null === $base && (!$source['active'] || null === MovementDecision::merge($current, [], $next)
                    || (!$current['imported_description_overridden'] && ImportStatementsAction::purpose($source['description'] ?? null) !== ImportStatementsAction::purpose($current['description'])))) {
                    $code = 'ambiguous_source';
                } elseif (null !== $base && ($hash !== $row['fingerprint'] || null !== $row['issue'])) {
                    $merged = MovementDecision::merge($current, $base, $next);
                    if (null === $merged) {
                        $code = 'manual_override_conflict';
                    } elseif ($next['active'] || null === $current['deleted_at']) {
                        $outcome = !$next['active'] ? 'deactivated' : (null === $current['deleted_at'] ? 'updated' : 'restored');
                        $changes[$current['id']] = $merged + ['old_account' => $current['money_account_id'], 'external_id' => $external];
                    }
                } elseif (null !== $base) {
                    $next = $base;
                }
                $pending[$guid] = compact('org', 'external', 'base', 'next', 'source', 'hash', 'code', 'outcome', 'current', 'row', 'save');
            }
            $rejected = null === $log ? [] : $this->cash->correctStatement($company, $changes);
            if (null === $log) {
                $days = [];
            }
            foreach ($days as $target => $dates) {
                ksort($dates);
                foreach ($dates as $date => $lines) {
                    $result = $this->cash->importBankStatementDay($company, $target, 'onec', new BankStatementDayInput(new \DateTimeImmutable($date), $lines), $log);
                    if ($result->created !== \count($lines)) {
                        throw new \RuntimeException('Изменился состав операций во время импорта.');
                    }
                }
            }
            $after = [] === $days && [] === $changes ? $existing : $this->cash->findStatementMovements($company, 'onec', $ids, true);
            $records = [];
            foreach ($pending as $guid => $item) {
                $before = $item['current'];
                $cash = $after[$item['external']] ?? null;
                $code = $item['code'] ?? $rejected[$before['id'] ?? ''] ?? null;
                $outcome = $item['outcome'];
                if (null !== $code) {
                    $blocked[$item['org']] = true;
                    $outcome = 'account_unlinked' === $code ? 'unlinked' : 'errors';
                    if ('errors' === $outcome) {
                        ++$counts['conflicts'];
                        ++$scopes[$item['org']]['conflicts'];
                    }
                    if (\count($issues) < 100) {
                        $issues[] = ['part' => $item['row']['part'], 'document' => $item['row']['pos'], 'code' => $code];
                    }
                }
                ++$counts[$outcome];
                ++$scopes[$item['org']][$outcome];
                $applied = $item['base'];
                if (null === $code) {
                    // Cash only changes deletion state while the document is inactive.
                    $applied = !$item['source']['active'] && !$item['next']['active'] && null !== $applied
                        ? ['active' => false, 'reason' => $item['source']['reason']] + $applied
                        : $item['next'] + ($applied ?? []);
                    unset($applied['keep_missing']);
                    if (null === $item['base'] && 'duplicates' === $outcome) {
                        $applied['party_manual'] = ($cash['party_inn'] ?? null) !== ($item['source']['party']['inn'] ?? null)
                            || (null !== ($cash['counterparty_id'] ?? null) && empty($cash['party_inn']));
                    }
                    $applied['party_id_known'] = true;
                    if (null === $item['base'] || 'created' === $outcome || isset($changes[$before['id'] ?? '']) && \array_key_exists('party', $changes[$before['id'] ?? ''])) {
                        $applied['party_id'] = $cash['counterparty_id'] ?? null;
                    }
                }
                $records[] = [
                    'guid' => $guid, 'org' => $item['org'], 'tx' => $cash['id'] ?? $item['row']['transaction_id'],
                    'received' => $item['source'], 'applied' => $applied, 'hash' => $item['hash'], 'issue' => $code,
                    'save' => $item['save'], 'action' => $code ?? $outcome, 'before' => $before, 'after' => $cash,
                ];
            }
            if (null !== $log) {
                $this->record($message, $at, $records);
            }
            $this->em->clear();
        } while (100 === \count($rows));
        foreach ($scopes as $org => $scope) {
            if (isset($scope['account_unlinked']) && !$scope['unlinked']) {
                ++$counts['unlinked'];
                ++$scopes[$org]['unlinked'];
                if (\count($issues) < 100) {
                    $issues[] = ['part' => null, 'document' => null, 'code' => 'account_unlinked'];
                }
            }
        }
        if (null !== $log && $header['snapshot_complete'] && !isset($blocked['*'])) {
            // An earlier unresolved document can be absent from this delivery.
            $unresolved = $db->fetchFirstColumn(<<<'SQL'
                SELECT DISTINCT m.organization_guid FROM onec_movement m
                WHERE m.connection_id = ? AND m.source_date BETWEEN ? AND ?
                  AND m.organization_guid IN (SELECT jsonb_array_elements_text(?::jsonb)::uuid)
                  AND m.transaction_id IS NOT NULL AND m.issue IS NOT NULL AND m.issue <> 'missing_in_snapshot'
                  AND NOT EXISTS (SELECT 1 FROM pg_temp.onec_seen s WHERE s.guid = m.guid)
                SQL, [$connection, $header['period_from'], $header['period_to'], $header['organization_guids']]);
            foreach ($unresolved as $org) {
                $blocked[$org] = true;
                ++$scopes[$org]['errors'];
                ++$counts['errors'];
                if (\count($issues) < 100) {
                    $issues[] = ['part' => null, 'document' => null, 'code' => 'unresolved_conflict'];
                }
            }
            $orgs = array_values(array_diff($organizations, array_keys($blocked)));
            $params = [$connection, $header['period_from'], $header['period_to'], $at, json_encode($orgs, \JSON_THROW_ON_ERROR)];
            // No movement was created. Retire the obsolete diagnostic, but keep a version barrier.
            $db->executeStatement(<<<'SQL'
                WITH retired AS (
                    UPDATE onec_movement m SET issue = NULL, snapshot_at = ?, package_id = ?, fingerprint = 'absent'
                    WHERE connection_id = ? AND source_date BETWEEN ? AND ? AND snapshot_at < ?
                      AND organization_guid IN (SELECT jsonb_array_elements_text(?::jsonb)::uuid)
                      AND transaction_id IS NULL AND issue IS NOT NULL
                      AND NOT EXISTS (SELECT 1 FROM pg_temp.onec_seen s WHERE s.guid = m.guid)
                    RETURNING connection_id, organization_guid, guid, package_id, received
                )
                INSERT INTO onec_decision (connection_id, organization_guid, guid, package_id, decided_at, action, changes)
                SELECT connection_id, organization_guid, guid, package_id, now(), 'absent_without_movement',
                    jsonb_build_object('source', received) FROM retired
                SQL, [$at, $message->packageId, ...$params]);
            $missing = $db->fetchAllKeyValue(<<<'SQL'
                WITH missing AS (
                UPDATE onec_movement m SET issue = 'missing_in_snapshot', snapshot_at = ?, package_id = ?
                WHERE connection_id = ? AND source_date BETWEEN ? AND ? AND snapshot_at < ?
                  AND organization_guid IN (SELECT jsonb_array_elements_text(?::jsonb)::uuid)
                  AND (applied->>'active')::boolean AND transaction_id IS NOT NULL
                  AND NOT COALESCE((applied->>'keep_missing')::boolean, false)
                  AND NOT COALESCE((applied->>'keep_deleted')::boolean, false)
                  AND (issue IS NULL OR issue = 'missing_in_snapshot')
                  AND NOT EXISTS (SELECT 1 FROM pg_temp.onec_seen s WHERE s.guid = m.guid)
                RETURNING organization_guid)
                SELECT organization_guid, count(*) FROM missing GROUP BY organization_guid
                SQL, [$at, $message->packageId, ...$params]);
            foreach ($missing as $org => $total) {
                $scopes[$org]['missing'] = $total;
                $counts['missing'] += $total;
            }
            $db->executeStatement(<<<'SQL'
                INSERT INTO onec_coverage (connection_id, period_from, period_to, snapshot_at, organization_guid)
                SELECT ?, ?, ?, ?, jsonb_array_elements_text(?::jsonb)::uuid
                ON CONFLICT (connection_id, organization_guid, period_from, period_to) DO UPDATE
                SET snapshot_at = excluded.snapshot_at WHERE onec_coverage.snapshot_at < excluded.snapshot_at
                SQL, $params);
            for ($i = 0; $i < $counts['missing'] && \count($issues) < 100; ++$i) {
                $issues[] = ['part' => null, 'document' => null, 'code' => 'missing_in_snapshot'];
            }
        }

        foreach ($scopes as $org => $scope) {
            $scopes[$org]['success'] = $header['snapshot_complete'] && !isset($blocked['*']) && !isset($blocked[$org]) && !$scope['missing']
                && (!$scope['stale'] || $scope['created'] + $scope['updated'] + $scope['restored'] + $scope['deactivated'] + $scope['duplicates'] + $scope['skipped'] > 0);
        }

        return $counts + compact('issues', 'scopes');
    }

    /** @param list<array<string,mixed>> $records */
    private function record(ImportPackage $message, string $at, array $records): void
    {
        $this->em->getConnection()->executeStatement(<<<'SQL'
            WITH input AS (
                SELECT guid, org, tx, received, applied, hash, issue, save, action, before, after FROM jsonb_to_recordset(?::jsonb) d(guid uuid, org uuid, tx uuid, received jsonb, applied jsonb,
                    hash text, issue text, save boolean, action text, before jsonb, after jsonb)
            ), audit AS (
                INSERT INTO onec_decision (connection_id, organization_guid, guid, package_id, decided_at, action, changes)
                SELECT ?, org, guid, ?, now(), action, jsonb_build_object('before', before, 'after', after, 'source', received)
                FROM input WHERE action <> 'duplicates' ON CONFLICT DO NOTHING
            )
            INSERT INTO onec_movement (connection_id, organization_guid, guid, package_id, transaction_id,
                snapshot_at, source_date, received, applied, fingerprint, issue)
            SELECT ?, org, guid, ?, tx, ?, (received->>'date')::date, received, applied, hash, issue FROM input WHERE save
            ON CONFLICT (connection_id, organization_guid, guid) DO UPDATE SET
                package_id = excluded.package_id, transaction_id = excluded.transaction_id, snapshot_at = excluded.snapshot_at,
                source_date = excluded.source_date, received = excluded.received, applied = excluded.applied,
                fingerprint = excluded.fingerprint, issue = excluded.issue
            SQL, [json_encode($records, \JSON_THROW_ON_ERROR), $message->connectionId, $message->packageId, $message->connectionId, $message->packageId, $at]);
    }
}
