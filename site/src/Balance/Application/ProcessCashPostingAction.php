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
                if (null !== $source && $source['date'] > $today) {
                    $this->db->update('balance_cash_sources', ['due' => $source['date'], 'failure' => 'Ожидает даты операции.'], $where);

                    return;
                }
                try {
                    $lines = null === $source ? [] : CashPostingSettings::preview($source, $book['currency'], $settings['rules'], $this->settings->choices($companyId));
                    $fingerprint = null === $source ? null : self::fingerprint($source['date'], $lines);
                    $result = ['due' => null, 'failure' => null];
                    if ($state['fingerprint'] !== $fingerprint) {
                        $reason = sprintf('ДДС %s, правила №%d', $sourceId, $settings['revision']);
                        $result['document_id'] = $this->ledger->replaceCashPosting($companyId, $owner, $state['document_id'], $source['date'] ?? $today, $reason, $sourceId.':'.Uuid::uuid7()->toString(), $lines);
                        $result['fingerprint'] = $fingerprint;
                    }
                    $this->db->update('balance_cash_sources', $result, $where);
                } catch (BalanceLedgerException $e) {
                    $this->db->update('balance_cash_sources', ['due' => null, 'failure' => $e->getMessage()], $where);
                }
            });
        } catch (AccessDeniedException) {
            $this->db->executeStatement(<<<'SQL'
                UPDATE balance_books SET cash_settings=jsonb_set(cash_settings - 'owner','{revision}',to_jsonb((cash_settings->>'revision')::int+1)) || '{"owner":null}'::jsonb
                WHERE company_id=? AND cash_settings->>'owner'=?
                SQL, [$companyId, $owner]);
        }
    }

    /** @param list<array{accountId:string,direction:string,amount:string}> $lines */
    public static function fingerprint(string $date, array $lines): string
    {
        return hash('sha256', json_encode([$date, $lines], \JSON_THROW_ON_ERROR));
    }
}
