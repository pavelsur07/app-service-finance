<?php

declare(strict_types=1);

namespace App\Balance\Application;

use App\Balance\Exception\BalanceLedgerException;
use App\Balance\Security\BalanceAccess;
use App\Company\Facade\CompanyFacade;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

final class GrantBalanceAccessAction
{
    public function __construct(private readonly Connection $db, private readonly BalanceAccess $access, private readonly CompanyFacade $companies)
    {
    }

    public function __invoke(string $companyId, string $actorId, string $userId, bool $prepare, bool $post, bool $managePeriods, bool $reopenPeriods = false): void
    {
        $this->save($companyId, $actorId, [['id' => $userId, 'after' => ['prepare' => $prepare, 'post' => $post, 'manage_periods' => $managePeriods, 'reopen_periods' => $reopenPeriods]]], false);
    }

    /** @param array<mixed> $changes */
    public function batch(string $companyId, string $actorId, array $changes): void
    {
        $this->save($companyId, $actorId, $changes, true);
    }

    /** @param array<string,mixed> $row
     * @return array<string,bool>
     */
    public static function rights(array $row): array
    {
        $rights = [];
        foreach (['prepare', 'post', 'manage_periods', 'reopen_periods'] as $name) {
            $rights[$name] = (bool) ($row['can_'.$name] ?? false);
        }

        return $rights;
    }

    /** @param array<mixed> $changes */
    private function save(string $companyId, string $actorId, array $changes, bool $compare): void
    {
        $this->access->require($companyId, $actorId, 'manage');
        $this->db->transactional(function () use ($companyId, $actorId, $changes, $compare): void {
            $this->access->lockForMutation($companyId, $actorId, 'manage');
            if (!$this->db->fetchOne('SELECT id FROM balance_books WHERE company_id=? FOR UPDATE', [$companyId])) {
                throw new BalanceLedgerException('Сначала создайте учетную книгу.');
            }
            $this->access->require($companyId, $actorId, 'manage');
            $members = $this->companies->memberFinancialWrites($companyId);
            $grants = $this->db->fetchAllAssociativeIndexed('SELECT user_id,can_prepare,can_post,can_manage_periods,can_reopen_periods FROM balance_access_grants WHERE company_id=?', [$companyId]);
            $seen = [];
            $changed = false;
            $now = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s.u');
            foreach ($changes as $change) {
                $userId = $change['id'] ?? null;
                if (!is_string($userId) || !Uuid::isValid($userId) || $actorId === $userId || isset($seen[$userId])) {
                    throw new BalanceLedgerException('Проверьте список участников.');
                }
                $seen[$userId] = true;
                $before = self::rights($grants[$userId] ?? []);
                $after = $change['after'] ?? null;
                if (!is_array($after) || 4 !== count($after) || array_diff_key($before, $after) || 4 !== count(array_filter($after, 'is_bool'))) {
                    throw new BalanceLedgerException('Укажите все четыре права.');
                }
                if ($compare) {
                    $expected = $change['before'] ?? null;
                    if (!is_array($expected) || 4 !== count($expected) || array_replace($before, $expected) !== $before) {
                        throw new BalanceLedgerException('Права изменились. Обновите страницу.', 409);
                    }
                }
                if (!isset($members[$userId]) && (!isset($grants[$userId]) || in_array(true, $after, true))) {
                    throw new BalanceLedgerException('Пользователь не имеет доступа к компании.');
                }
                if (array_replace($before, $after) === $before) {
                    continue;
                }
                ['prepare' => $prepare,'post' => $post,'manage_periods' => $managePeriods,'reopen_periods' => $reopenPeriods] = $after;
                $this->db->executeStatement('INSERT INTO balance_access_grants (id,company_id,user_id,can_prepare,can_post,can_manage_periods,can_reopen_periods) VALUES (?,?,?,?,?,?,?) ON CONFLICT (company_id,user_id) DO UPDATE SET can_prepare=EXCLUDED.can_prepare,can_post=EXCLUDED.can_post,can_manage_periods=EXCLUDED.can_manage_periods,can_reopen_periods=EXCLUDED.can_reopen_periods', [Uuid::uuid7()->toString(), $companyId, $userId, $prepare, $post, $managePeriods, $reopenPeriods], [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::BOOLEAN, ParameterType::BOOLEAN, ParameterType::BOOLEAN]);
                $changed = true;
                $this->db->insert('balance_audit_events', ['id' => Uuid::uuid7()->toString(), 'company_id' => $companyId, 'object_type' => 'access', 'object_id' => $userId, 'action' => 'grant_changed', 'author_id' => $actorId, 'changes' => json_encode($after + ['before' => $before], \JSON_THROW_ON_ERROR), 'created_at' => $now]);
            }
            if ($changed) {
                $this->db->executeStatement('UPDATE balance_books SET version=version+1,updated_at=? WHERE company_id=?', [$now, $companyId]);
            }
        });
    }
}
