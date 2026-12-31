<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Cash\Facade\CashFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ProcessCashPostingAction
{
    public function __construct(private Connection $db, private CashPostingSettings $settings, private BalanceAccess $access, private CashFacade $cash, private BalanceLedgerService $ledger)
    {
    }

    public function __invoke(string $companyId, string $sourceId): void
    {
        $owner = $this->settings->read($companyId)['owner'];
        if (null === $owner) {
            return;
        }
        try {
            $this->db->transactional(function () use ($companyId, $sourceId, $owner): void {
                $this->access->lockForDelegatedMutation($companyId, $owner, 'manage');
                $book = $this->db->fetchAssociative('SELECT start_date,currency,initialized FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId]);
                $settings = $this->settings->read($companyId);
                if (!$book || !$book['initialized'] || $owner !== $settings['owner']) {
                    return;
                }
                $where = ['company_id' => $companyId, 'source_id' => $sourceId];
                $state = $this->db->fetchAssociative('SELECT document_id,fingerprint FROM balance_cash_sources WHERE company_id=? AND source_id=? AND due IS NOT NULL FOR UPDATE', [$companyId, $sourceId]);
                if (!$state) {
                    return;
                }
                $today = CashPostingSettings::today();
                $source = $this->cash->balanceSources($companyId, $book['start_date'], '9999-12-31', $sourceId)[0] ?? null;
                $future = null !== $source && $source['date'] > $today ? $source['date'] : null;
                if (null !== $future || ($source['beforeOpening'] ?? false) || ($source['targetBeforeOpening'] ?? false)) {
                    $source = null;
                }
                try {
                    $lines = null === $source ? [] : CashPostingSettings::preview($source, $book['currency'], $settings['rules'], $this->settings->choices($companyId));
                    $fingerprint = null === $source ? null : self::fingerprint($source['date'], $lines);
                    $result = ['due' => $future, 'failure' => null === $future ? null : 'Ожидает даты операции.'];
                    if ($state['fingerprint'] !== $fingerprint) {
                        $reason = sprintf('ДДС %s, правила №%d', $sourceId, $settings['revision']);
                        $result['document_id'] = $this->ledger->replaceCashPosting($companyId, $owner, $state['document_id'], $source['date'] ?? $today, $reason, $sourceId.':'.Uuid::uuid7()->toString(), $lines);
                        $result['fingerprint'] = $fingerprint;
                        // Расход мог опередить поступление на другом воркере.
                        $this->db->executeStatement('UPDATE balance_cash_sources SET due=CURRENT_TIMESTAMP WHERE company_id=? AND due IS NULL AND failure LIKE ?', [$companyId, BalanceLedgerService::NEGATIVE_BALANCE.'%']);
                    }
                    $document = $result['document_id'] ?? (null === $fingerprint ? null : $state['document_id']);
                    $outcome = $result['failure'] ?? (null === $document ? 'Исключено' : 'Проведено');
                } catch (BalanceLedgerException $e) {
                    $result = ['due' => null, 'failure' => $e->getMessage()];
                    $document = null;
                    $outcome = $e->getMessage();
                }
                $this->db->update('balance_cash_sources', $result, $where);
                $this->db->executeStatement(<<<'SQL'
                    INSERT INTO balance_audit_events(id,company_id,object_type,object_id,action,author_id,changes,created_at)
                    VALUES (?,?,'cash_sync',?,'processed',?,?::jsonb,clock_timestamp() AT TIME ZONE 'Europe/Moscow')
                    SQL, [Uuid::uuid7()->toString(), $companyId, $sourceId, $owner, json_encode(['result' => $outcome, 'document' => $document], \JSON_THROW_ON_ERROR)]);
            });
        } catch (AccessDeniedException) {
            $this->db->executeStatement(<<<'SQL'
                WITH stopped AS (
                    UPDATE balance_books SET cash_settings=jsonb_set(cash_settings - 'owner','{revision}',to_jsonb((cash_settings->>'revision')::int+1)) || '{"owner":null}'::jsonb
                    WHERE company_id=? AND cash_settings->>'owner'=?
                    RETURNING id,company_id,cash_settings
                )
                INSERT INTO balance_audit_events(id,company_id,object_type,object_id,action,author_id,changes,created_at)
                SELECT gen_random_uuid(),company_id,'book',id,'cash_settings',NULL,
                    jsonb_build_object('revision',cash_settings->'revision','previous_owner',?::text,'reason','access_revoked'),CURRENT_TIMESTAMP
                FROM stopped
                SQL, [$companyId, $owner, $owner]);
        }
    }

    /** @param list<array{accountId:string,direction:string,amount:string}> $lines */
    public static function fingerprint(string $date, array $lines): string
    {
        return hash('sha256', json_encode([$date, $lines], \JSON_THROW_ON_ERROR));
    }
}
