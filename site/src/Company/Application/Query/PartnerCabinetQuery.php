<?php

declare(strict_types=1);

namespace App\Company\Application\Query;

use Doctrine\DBAL\Connection;

final readonly class PartnerCabinetQuery
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array<string,mixed>|false */
    public function preview(string $token, string $address): array|false
    {
        return $this->db->fetchAssociative('SELECT u.email,i.kind FROM partner_invite i JOIN "user" u ON u.id=i.partner_id JOIN owner_account o ON o.owner_id=u.id AND o.outsourcer WHERE i.digest=? AND i.email=? AND i.expires_at>clock_timestamp()', [hash('sha256', $token), mb_strtolower($address)]);
    }

    /** @return array<string,mixed> */
    public function __invoke(string $id, string $search = '', int $page = 1): array
    {
        $manager = (bool) $this->db->fetchOne('SELECT outsourcer FROM owner_account WHERE owner_id=?', [$id]);
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT s.id, s.company_id, co.name, u.email AS client, s.permission, a.permission AS assigned,
                   c.suspended, c.partner_id, c.expires_at, c.expires_at<=clock_timestamp() AS expired
            FROM partner_scope s JOIN partner_contract c USING(client_id)
            JOIN owner_account p ON p.owner_id=c.partner_id AND p.outsourcer
            JOIN companies co ON co.id=s.company_id AND co.account_id=s.client_id AND co.deletion_requested_at IS NULL
            JOIN "user" u ON u.id=c.client_id
            LEFT JOIN partner_assignment a ON a.scope_id=s.id AND a.employee_id=:id
            WHERE (c.partner_id=:id OR (a.employee_id=:id AND NOT c.suspended AND (c.expires_at IS NULL OR c.expires_at>clock_timestamp())
                  AND EXISTS (SELECT 1 FROM account_member m WHERE m.user_id=:id AND m.account_id=c.partner_id)))
              AND (co.name ILIKE :search OR u.email ILIKE :search)
            ORDER BY u.email, co.name, co.id LIMIT 51 OFFSET :skip
            SQL, ['id' => $id, 'search' => '%'.$search.'%', 'skip' => ($page - 1) * 50]);
        $assignments = [];
        foreach ($this->db->fetchAllAssociative('SELECT a.scope_id, a.employee_id, a.permission FROM partner_assignment a JOIN partner_scope s ON s.id=a.scope_id JOIN partner_contract c USING(client_id) WHERE c.partner_id=? OR c.client_id=?', [$id, $id]) as $item) {
            $assignments[$item['scope_id']][$item['employee_id']] = $item['permission'];
        }

        return [
            'manager' => $manager,
            'search' => $search,
            'page' => $page,
            'more' => \count($rows) > 50,
            'clients' => \array_slice($rows, 0, 50),
            'assignments' => $assignments,
            'team' => $manager ? $this->db->fetchAllKeyValue('SELECT id,email FROM "user" WHERE id=? OR id IN (SELECT user_id FROM account_member WHERE account_id=?) ORDER BY email', [$id, $id]) : [],
            'companies' => $this->db->fetchAllKeyValue('SELECT id,name FROM companies WHERE account_id=? AND deletion_requested_at IS NULL ORDER BY name', [$id]),
            'contract' => $this->db->fetchAssociative('SELECT c.consent_id,u.email,c.suspended,c.expires_at FROM partner_contract c JOIN "user" u ON u.id=c.partner_id WHERE client_id=?', [$id]),
            'scopes' => $this->db->fetchAllAssociative('SELECT s.id,co.name,s.permission,string_agg(u.email, ? ORDER BY u.email) AS employees FROM partner_scope s JOIN companies co ON co.id=s.company_id LEFT JOIN partner_assignment a ON a.scope_id=s.id LEFT JOIN "user" u ON u.id=a.employee_id WHERE s.client_id=? GROUP BY s.id,co.name', [', ', $id]),
            'history' => $this->db->fetchAllAssociative('SELECT h.event,h.recorded_at,u.email AS actor,e.email AS employee,co.name FROM partner_history h LEFT JOIN "user" u ON u.id=h.actor_id LEFT JOIN "user" e ON e.id=h.employee_id LEFT JOIN companies co ON co.id=h.company_id AND co.account_id=h.client_id WHERE h.client_id=? OR h.partner_id=? ORDER BY h.id DESC LIMIT 50', [$id, $id]),
        ];
    }
}
