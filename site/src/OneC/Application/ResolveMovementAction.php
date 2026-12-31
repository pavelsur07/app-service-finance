<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\Cash\Facade\CashFacade;
use App\Company\Facade\CompanyFacade;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use Doctrine\ORM\EntityManagerInterface;

final readonly class ResolveMovementAction
{
    public function __construct(
        private EntityManagerInterface $em,
        private OneCConnectionRepository $connections,
        private CompanyFacade $companies,
        private CashFacade $cash,
        private \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $events,
    ) {
    }

    public function __invoke(string $company, string $connection, string $org, string $guid, string $package, string $decision, string $actor, string $version = ''): void
    {
        $this->em->wrapInTransaction(function () use ($company, $connection, $org, $guid, $package, $decision, $actor, $version): void {
            $db = $this->em->getConnection();
            $this->companies->lockFinancialMaintenance($company);
            $owner = $this->connections->lockForCompany($connection, $company);
            $key = [$connection, $org, $guid, $package];
            $row = $db->fetchAssociative(<<<'SQL'
                SELECT (m.received->>'active')::boolean AS active, m.received, m.applied, m.transaction_id, m.issue, b.money_account_id, b.currency
                FROM onec_movement m JOIN onec_organization o ON o.connection_id = m.connection_id AND o.guid = m.organization_guid
                JOIN onec_bank_account b ON b.connection_id = m.connection_id AND b.organization_guid = m.organization_guid
                    AND b.guid = (m.received->>'bank')::uuid
                WHERE m.connection_id = ? AND m.organization_guid = ? AND m.guid = ? AND m.package_id = ?
                  AND o.export_allowed AND o.present AND b.present FOR UPDATE OF m
                SQL, $key);
            if (!$row || ('undo' !== $decision && !$owner->reconcileEnabled) || 'connected' !== $owner->status
                || !\in_array($decision, match ($row['issue']) {
                    null => ['undo'],
                    'manual_deletion', 'linked_transaction', 'closed_period', 'currency_mismatch', 'account_unlinked', 'ambiguous_source' => ['keep'],
                    'manual_override_conflict' => [$row['active'] ? 'apply' : 'cancel', 'keep'],
                    'missing_in_snapshot' => ['cancel', 'keep'],
                    default => [],
                }, true)) {
                throw new \DomainException('Расхождение недоступно или уже изменилось.');
            }
            $external = $owner->baseId.':'.$guid;
            $target = $row['money_account_id'];
            if (null === $target || !$this->cash->lockAvailableStatementTarget($company, $target, $row['currency'])) {
                throw new \DomainException('Проверьте привязку счёта.');
            }
            try {
                $this->cash->lockStatementImportUntilCommit($company, $target);
            } catch (\Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException $e) {
                throw new \DomainException('Счёт занят. Повторите решение позже.', previous: $e);
            }
            $before = $this->cash->findStatementMovements($company, 'onec', [$external], true)[$external] ?? null;
            $source = json_decode($row['received'], true, flags: \JSON_THROW_ON_ERROR);
            $base = json_decode($row['applied'] ?? 'null', true, flags: \JSON_THROW_ON_ERROR);
            $closed = $this->companies->getFinanceLockBefore($company)?->format('Y-m-d');
            if (!$before || $before['id'] !== $row['transaction_id'] || ('apply' === $decision && null !== $before['deleted_at']) || ('cancel' === $decision && null !== $before['deleted_at'])
                || ('keep' !== $decision && $row['currency'] !== $source['currency']) || ('keep' !== $decision && null !== $closed && min($before['occurred_at'], $source['date']) < $closed)) {
                throw new \DomainException('Операция недоступна для изменения.');
            }
            if ('cancel' === $decision && 'missing_in_snapshot' === $row['issue'] && $version !== MovementDecision::version($before)) {
                throw new \DomainException('Операция изменилась. Обновите карточку.');
            }
            if ('manual_override_conflict' === $row['issue'] && !$db->fetchOne(<<<'SQL'
                SELECT 1 FROM onec_decision WHERE connection_id = ? AND organization_guid = ? AND guid = ? AND package_id = ?
                  AND action = 'manual_override_conflict' AND changes->'before' = ?::jsonb
                SQL, [...$key, json_encode($before, \JSON_THROW_ON_ERROR)])) {
                throw new \DomainException('Операция изменилась. Повторите выгрузку.');
            }
            $next = $source + ['account' => $target];
            if ('undo' === $decision) {
                $saved = $db->fetchOne(<<<'SQL'
                    SELECT changes FROM onec_decision
                    WHERE connection_id = ? AND organization_guid = ? AND guid = ? AND package_id = ?
                      AND action IN ('created', 'updated', 'deactivated', 'restored', 'apply', 'cancel')
                      AND changes->'after' = ?::jsonb
                      AND NOT EXISTS (
                          SELECT 1 FROM onec_decision WHERE connection_id = ? AND organization_guid = ?
                          AND guid = ? AND package_id = ? AND action = 'undo'
                      )
                    SQL, [...$key, json_encode($before, \JSON_THROW_ON_ERROR), ...$key]);
                if (false === $saved) {
                    throw new \DomainException('Операция изменилась или решение уже отменено.');
                }
                $old = json_decode($saved, true, flags: \JSON_THROW_ON_ERROR)['before'];
                if (null === $old || null !== $old['deleted_at']) {
                    $next['active'] = false;
                    $next['reason'] = 'undo';
                } else {
                    $linked = $db->fetchOne('SELECT 1 FROM onec_bank_account WHERE connection_id = ? AND organization_guid = ? AND money_account_id = ? AND present FOR SHARE',
                        [$connection, $org, $old['money_account_id']]);
                    if (!$linked || !$this->cash->lockAvailableStatementTarget($company, $old['money_account_id'], $old['currency'])) {
                        throw new \DomainException('Исходная привязка недоступна.');
                    }
                    $next = [
                        'active' => true, 'date' => $old['occurred_at'], 'currency' => $old['currency'],
                        'direction' => $old['direction'], 'amount' => $old['amount'], 'account' => $old['money_account_id'],
                        'description' => $old['description'], 'restore_party_id' => $old['counterparty_id'],
                    ];
                }
            }
            if ('cancel' === $decision) {
                $next['active'] = false;
                $next['reason'] = 'missing_in_snapshot' === $row['issue'] ? 'confirmed_missing' : $source['reason'];
            }
            if ('keep' !== $decision) {
                $values = 'apply' === $decision ? MovementDecision::merge($before, $base, $next, true) : $next;
                if (null === $values) {
                    throw new \DomainException('Не удалось согласовать изменения.');
                }
                $changes = [$before['id'] => $values + ['old_account' => $before['money_account_id'], 'external_id' => $external]];
                if ([] !== $this->cash->correctStatement($company, $changes)) {
                    throw new \DomainException('Изменение нарушит связи операции.');
                }
            }
            $after = $this->cash->findStatementMovements($company, 'onec', [$external], true)[$external];
            $applied = $next + ['party_id_known' => true, 'party_id' => $after['counterparty_id'], 'party_manual' => false] + ($base ?? []);
            if ('apply' === $decision && !\array_key_exists('party', $values)) {
                $applied['party_id'] = $base['party_id'] ?? null;
                $applied['party_manual'] = $base['party_manual'] ?? false;
            }
            if ('cancel' === $decision && null !== $base) {
                $applied = ['active' => false, 'reason' => $next['reason']] + $base;
            }
            if ('keep' === $decision) {
                $applied['party_manual'] = true;
                $applied['keep_missing'] = 'missing_in_snapshot' === $row['issue'];
                $applied['keep_deleted'] = null !== $before['deleted_at'];
                if (!\in_array($row['issue'], ['manual_override_conflict', 'missing_in_snapshot', 'manual_deletion'], true)) {
                    // Acknowledging a technical obstacle cannot establish a trusted Cash baseline.
                    $applied = $base;
                }
            }
            if ('undo' === $decision) {
                $applied['keep_missing'] = true;
            }
            $db->executeStatement(<<<'SQL'
                UPDATE onec_movement SET issue = NULL, applied = ?::jsonb,
                    fingerprint = CASE WHEN ? = 'cancel' AND issue = 'missing_in_snapshot' THEN 'confirmed_missing' ELSE fingerprint END
                WHERE connection_id = ? AND organization_guid = ? AND guid = ? AND package_id = ?
                SQL, [null === $applied ? null : json_encode($applied, \JSON_THROW_ON_ERROR), $decision, ...$key]);
            $db->executeStatement(<<<'SQL'
                INSERT INTO onec_decision (connection_id, organization_guid, guid, package_id, actor, decided_at, action, changes)
                VALUES (?, ?, ?, ?, ?, now(), ?, ?::jsonb)
                SQL, [...$key, $actor, $decision, json_encode(compact('before', 'after', 'source'), \JSON_THROW_ON_ERROR)]);
        });
        if ('keep' !== $decision) {
            $this->events->dispatch(new \App\Cash\Domain\Event\CashTransactionsChanged($company));
        }
    }
}
