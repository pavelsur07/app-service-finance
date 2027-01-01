<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Finance\Facade\FinanceFacade;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/** Одна отметка очереди: создать, заменить или сторнировать документ Баланса по документу ОПиУ. Одна транзакция. */
final readonly class ProcessAccrualAction
{
    public function __construct(private Connection $db, private CashPostingSettings $settings, private BalanceAccess $access, private FinanceFacade $finance, private AccrualCalculator $calculator, private BalanceLedgerService $ledger)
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
                $from = $settings['accrualFrom'] ?? null;
                if (!$book || !$book['initialized'] || $owner !== $settings['owner'] || null === $from) {
                    return;
                }
                $state = $this->db->fetchAssociative('SELECT document_id,fingerprint FROM balance_accrual_sources WHERE company_id=? AND source_id=? AND due IS NOT NULL FOR UPDATE', [$companyId, $sourceId]);
                if (!$state) {
                    return;
                }
                $today = CashPostingSettings::today();
                $document = $this->finance->accrualDocuments($companyId, $from, '9999-12-30', [$sourceId])[0] ?? null;
                $payment = $document?->cashTransactionId;
                $future = null !== $document && $document->date > $today ? $document->date : null;
                if (null !== $future) {
                    $document = null;
                }
                try {
                    $lines = [];
                    $manual = $document?->manual;
                    if (null !== $document && null === $manual) {
                        $lines = $this->calculator->calculate($companyId, [$document], $book, $settings, $this->settings->choices($companyId))[$document->id];
                        if ($lines instanceof BalanceLedgerException) {
                            throw $lines;
                        }
                    }
                    $fingerprint = null === $document || null !== $manual ? null : ProcessCashPostingAction::fingerprint($document->date, $lines);
                    $result = ['due' => $future, 'failure' => null === $future ? $manual : 'Ожидает даты документа.'];
                    if ($state['fingerprint'] !== $fingerprint) {
                        $result['document_id'] = $this->ledger->replaceCashPosting($companyId, $owner, $state['document_id'], $document->date ?? $today, sprintf('Документ ОПиУ, правила №%d', $settings['revision']), $sourceId.':'.Uuid::uuid7()->toString(), $lines, 'accrual');
                        $result['fingerprint'] = $fingerprint;
                        $this->settings->retryNegative($companyId);
                    }
                    $posted = array_key_exists('document_id', $result) ? $result['document_id'] : $state['document_id'];
                    $outcome = $result['failure'] ?? (null === $posted ? 'Исключено' : 'Проведено');
                } catch (BalanceLedgerException $e) {
                    $result = ['due' => null, 'failure' => $e->getMessage()];
                    $posted = null;
                    $outcome = $e->getMessage();
                }
                $this->db->update('balance_accrual_sources', $result + ['payment_id' => $payment], ['company_id' => $companyId, 'source_id' => $sourceId]);
                $this->db->executeStatement(<<<'SQL'
                    INSERT INTO balance_audit_events(id,company_id,object_type,object_id,action,author_id,changes,created_at)
                    VALUES (?,?,'accrual_sync',?,'processed',?,?::jsonb,clock_timestamp() AT TIME ZONE 'Europe/Moscow')
                    SQL, [Uuid::uuid7()->toString(), $companyId, $sourceId, $owner, json_encode(['result' => $outcome, 'document' => $posted], \JSON_THROW_ON_ERROR)]);
            });
        } catch (AccessDeniedException) {
            $this->settings->revoke($companyId, $owner);
        }
    }
}
