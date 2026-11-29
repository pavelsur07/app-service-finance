<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Query;

use App\Admin\Application\DTO\AdminUserListItem;
use App\Admin\Application\DTO\AdminUsersFilter;
use App\Admin\Application\DTO\AdminUsersPage;
use App\Company\Entity\CompanyMember;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

final readonly class AdminUsersListQuery
{
    public function __construct(private Connection $db)
    {
    }

    /** @companyScopeExempt admin: глобальный список пользователей */
    public function page(AdminUsersFilter $filter, \DateTimeImmutable $recentSince): AdminUsersPage
    {
        $offset = min($filter->page - 1, intdiv(\PHP_INT_MAX, $filter->perPage)) * $filter->perPage;
        $search = '' === $filter->search ? '' : '%'.addcslashes($filter->search, '\\%_').'%';

        // Вкладки пересекаются. Итоги глобальны, счётчики вкладок учитывают поиск и период.
        // LEFT JOIN сохраняет метаданные, даже если выборка страницы пуста.
        $rows = $this->db->fetchAllAssociative(
            <<<'SQL'
                WITH matched AS (
                    SELECT u.id, u.email, u.created_at, u.roles,
                           EXISTS (SELECT 1 FROM companies c WHERE c.user_id = u.id) AS owns,
                           EXISTS (SELECT 1 FROM company_members m WHERE m.user_id = u.id AND m.status = :active) AS member,
                           jsonb_exists_any(u.roles::jsonb, ARRAY['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']) AS admin
                    FROM "user" u
                    WHERE (NOT :newOnly OR u.created_at >= :recentSince)
                      AND (:search = '' OR u.email ILIKE :search
                           OR EXISTS (SELECT 1 FROM companies c
                                      WHERE c.user_id = u.id AND (c.name ILIKE :search OR c.inn ILIKE :search))
                           OR EXISTS (SELECT 1 FROM company_members m INNER JOIN companies c ON c.id = m.company_id
                                      WHERE m.user_id = u.id AND m.status = :active
                                        AND (c.name ILIKE :search OR c.inn ILIKE :search)))
                ), counts AS (
                    SELECT count(*) AS all_count, count(*) FILTER (WHERE owns) AS owner_count,
                           count(*) FILTER (WHERE NOT owns AND member) AS user_count,
                           count(*) FILTER (WHERE NOT owns AND NOT member) AS none_count,
                           count(*) FILTER (WHERE admin) AS admin_count
                    FROM matched
                ), summary AS (
                    SELECT count(*) AS total, count(*) FILTER (WHERE created_at >= :recentSince) AS new_count
                    FROM "user"
                ), page AS (
                    SELECT id, email, created_at, roles FROM matched
                    WHERE CASE :tab
                        WHEN 'owner' THEN owns
                        WHEN 'user' THEN NOT owns AND member
                        WHEN 'none' THEN NOT owns AND NOT member
                        WHEN 'admin' THEN admin
                        ELSE TRUE
                    END
                    ORDER BY created_at DESC, id DESC LIMIT :limit OFFSET :offset
                )
                SELECT page.id, page.email, page.created_at, page.roles,
                       counts.all_count, counts.owner_count, counts.user_count, counts.none_count, counts.admin_count,
                       summary.total, summary.new_count
                FROM counts CROSS JOIN summary LEFT JOIN page ON TRUE
                ORDER BY page.created_at DESC, page.id DESC
                SQL,
            [
                'active' => CompanyMember::STATUS_ACTIVE,
                'newOnly' => $filter->newOnly,
                'recentSince' => $recentSince,
                'search' => $search,
                'tab' => $filter->tab,
                'limit' => $filter->perPage,
                'offset' => $offset,
            ],
            ['newOnly' => ParameterType::BOOLEAN, 'recentSince' => Types::DATETIME_IMMUTABLE, 'limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $users = [];
        foreach ($rows as $row) {
            if (null === $row['id']) {
                continue;
            }
            /** @var list<string> $roles */
            $roles = json_decode((string) $row['roles'], true, flags: \JSON_THROW_ON_ERROR);
            $roles[] = 'ROLE_USER';
            $users[] = new AdminUserListItem((string) $row['id'], (string) $row['email'], new \DateTimeImmutable((string) $row['created_at']), array_values(array_unique($roles)));
        }

        $metadata = $rows[0];

        return new AdminUsersPage($users, [
            'all' => (int) $metadata['all_count'],
            'owner' => (int) $metadata['owner_count'],
            'user' => (int) $metadata['user_count'],
            'none' => (int) $metadata['none_count'],
            'admin' => (int) $metadata['admin_count'],
        ], (int) $metadata['total'], (int) $metadata['new_count']);
    }
}
