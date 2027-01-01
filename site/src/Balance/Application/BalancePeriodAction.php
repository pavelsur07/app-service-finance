<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Infrastructure\Query\LedgerQuery;
use App\Balance\Security\BalanceAccess;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

final class BalancePeriodAction
{
    public function __construct(private readonly Connection $db, private readonly BalanceAccess $access, private readonly PeriodChecks $checks)
    {
    }

    /** @return array{drafts:int} */
    public function __invoke(string $companyId, string $actorId, string $month, bool $close, string $reason): array
    {
        $this->access->require($companyId, $actorId, $close ? 'manage_periods' : 'reopen_periods');

        $date = LedgerQuery::date($month);
        if ($date->format('Y-m-01') !== $month || (!$close && '' === trim($reason))) {
            throw new BalanceLedgerException('Укажите начало месяца и основание.');
        }

        return $this->db->transactional(function () use ($companyId, $actorId, $month, $close, $reason): array {
            $this->access->lockForMutation($companyId, $actorId, $close ? 'manage_periods' : 'reopen_periods');
            $book = $this->db->fetchAssociative('SELECT id,initialized,start_date FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId]);
            $this->access->require($companyId, $actorId, $close ? 'manage_periods' : 'reopen_periods');
            if (!$book || !$book['initialized']) {
                throw new BalanceLedgerException('Сначала проведите начальные остатки.');
            }
            $last = $this->checks->lastClosed($companyId);
            $changes = ['month' => $month, 'reason' => trim($reason)];
            if ($close) {
                $result = $this->checks->inspect($companyId, $month, $this->checks->eligible($book['start_date'], $last));
                if (null !== $result['error']) {
                    throw new BalanceLedgerException($result['error']);
                }
                $drafts = $result['drafts'];
                $changes += ['checks' => $result['checks'], 'drafts' => $drafts] + (0 === $result['manual'] ? [] : ['manual' => $result['manual']]);
            } elseif ($last === $month) {
                $drafts = $this->checks->drafts($companyId, $month);
            } else {
                throw new BalanceLedgerException('Переоткрыть можно только последний закрытый месяц.');
            }
            $now = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
            $id = $this->db->fetchOne('SELECT id FROM balance_periods WHERE company_id=? AND month=?', [$companyId, $month]) ?: Uuid::uuid7()->toString();
            $this->db->executeStatement('INSERT INTO balance_periods (id,company_id,month,is_closed,changed_by,reason,changed_at) VALUES (?,?,?,?,?,?,?) ON CONFLICT (company_id,month) DO UPDATE SET is_closed=EXCLUDED.is_closed,changed_by=EXCLUDED.changed_by,reason=EXCLUDED.reason,changed_at=EXCLUDED.changed_at', [$id, $companyId, $month, $close, $actorId, trim($reason), $now], [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING]);
            $this->db->executeStatement('UPDATE balance_books SET version=version+1,updated_at=? WHERE company_id=?', [$now, $companyId]);
            $this->db->insert('balance_audit_events', ['id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'period', 'object_id' => $id, 'action' => $close ? 'closed' : 'reopened', 'author_id' => $actorId, 'changes' => json_encode($changes, \JSON_THROW_ON_ERROR), 'created_at' => $now]);

            return ['drafts' => $drafts];
        });
    }
}
