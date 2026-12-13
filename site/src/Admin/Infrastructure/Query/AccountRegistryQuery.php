<?php

declare(strict_types=1);

namespace App\Admin\Infrastructure\Query;

use Doctrine\DBAL\Connection;

final readonly class AccountRegistryQuery
{
    private const SELECT = <<<'SQL'
        SELECT a.owner_id AS id, u.email, a.display_name AS name, a.version,
          CASE WHEN a.outsourcer THEN 'partner'
            WHEN EXISTS(SELECT 1 FROM partner_history h WHERE h.partner_id=a.owner_id AND h.event='admin_suspend') THEN 'suspended'
            ELSE 'business' END AS status,
          EXISTS(SELECT 1 FROM partner_contract k WHERE k.client_id=a.owner_id AND (k.expires_at IS NULL OR k.expires_at>now())) AS served,
          (SELECT count(*) FROM companies c WHERE c.user_id=a.owner_id AND c.deletion_requested_at IS NULL) AS companies,
          (SELECT count(*) FROM account_member m WHERE m.account_id=a.owner_id) AS employees,
          (SELECT count(*) FROM partner_contract k WHERE k.partner_id=a.owner_id AND (k.expires_at IS NULL OR k.expires_at>now())) AS clients,
          (SELECT count(*) FROM partner_contract k JOIN partner_scope s USING(client_id) JOIN companies c ON c.id=s.company_id AND c.account_id=k.client_id
            WHERE k.partner_id=a.owner_id AND c.deletion_requested_at IS NULL AND (k.expires_at IS NULL OR k.expires_at>now())) AS managed,
          EXISTS(SELECT 1 FROM companies c WHERE c.user_id=a.owner_id AND c.account_id IS DISTINCT FROM c.user_id) AS attention
        FROM owner_account a JOIN "user" u ON u.id=a.owner_id
        SQL;

    public function __construct(private Connection $db)
    {
    }

    /** @return array<string,mixed> */
    public function page(string $query, string $tab, int $page): array
    {
        $filter = match ($tab) {
            'attention', 'served' => $tab,
            'business', 'partner', 'suspended' => "status='".$tab."'",
            default => 'true',
        };
        $sql = self::SELECT.<<<'SQL'

             WHERE (a.display_name ILIKE :q OR u.email ILIKE :q OR EXISTS (
                SELECT 1 FROM companies c WHERE c.user_id=a.owner_id AND (c.name ILIKE :q OR c.inn ILIKE :q)))
            SQL;
        $params = ['q' => '%'.$query.'%'];
        $summary = $this->db->fetchAssociative("SELECT count(*) AS total, count(*) FILTER(WHERE status='partner') AS partners, count(*) FILTER(WHERE status='business') AS businesses, count(*) FILTER(WHERE status='suspended') AS suspended, COALESCE(sum(companies),0)::int AS companies, count(*) FILTER(WHERE $filter) AS matches FROM ($sql) registry", $params);
        $rows = $this->db->fetchAllAssociative("SELECT id,email,name,status,companies,employees,clients,managed,served,attention FROM ($sql) registry WHERE $filter ORDER BY email,id LIMIT 25 OFFSET :offset", $params + ['offset' => ($page - 1) * 25]);

        return ['rows' => $rows, 'summary' => $summary];
    }

    /** @return array<string,mixed>|null */
    public function card(string $id): ?array
    {
        $account = $this->db->fetchAssociative(self::SELECT.' WHERE a.owner_id=?', [$id]);
        if (!$account) {
            return null;
        }

        return [
            'account' => $account,
            'companies' => $this->db->fetchAllAssociative('SELECT name,inn,account_id IS NOT NULL AS linked FROM companies WHERE user_id=? AND deletion_requested_at IS NULL ORDER BY name', [$id]),
            'team' => $this->db->fetchFirstColumn('SELECT u.email FROM account_member m JOIN "user" u ON u.id=m.user_id WHERE m.account_id=? ORDER BY u.email', [$id]),
            'clients' => $this->db->fetchAllAssociative('SELECT u.email,k.suspended,(((k.expires_at AT TIME ZONE current_setting(\'TimeZone\')) AT TIME ZONE \'Europe/Moscow\')::date-1)::text AS until,count(c.id) AS companies FROM partner_contract k JOIN "user" u ON u.id=k.client_id LEFT JOIN partner_scope s USING(client_id) LEFT JOIN companies c ON c.id=s.company_id AND c.account_id=k.client_id AND c.deletion_requested_at IS NULL WHERE k.partner_id=? GROUP BY k.client_id,u.email ORDER BY u.email', [$id]),
            'partner' => $this->db->fetchOne('SELECT u.email FROM partner_contract k JOIN "user" u ON u.id=k.partner_id WHERE k.client_id=? AND (k.expires_at IS NULL OR k.expires_at>now())', [$id]) ?: null,
            'history' => $this->db->fetchAllAssociative('SELECT h.event,h.recorded_at,h.reason,u.email AS actor FROM partner_history h LEFT JOIN "user" u ON u.id=h.actor_id WHERE (h.partner_id=? OR h.client_id=?) AND h.event<>\'cash_entry\' ORDER BY h.id DESC LIMIT 50', [$id, $id]),
        ];
    }
}
