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
        return $this->db->fetchAssociative('SELECT u.email,i.kind,i.suggestion,i.expires_at FROM partner_invite i JOIN "user" u ON u.id=i.partner_id JOIN owner_account o ON o.owner_id=u.id AND o.outsourcer WHERE i.digest=? AND i.email=? AND i.expires_at>clock_timestamp()', [hash('sha256', $token), mb_strtolower($address)]);
    }

    public function participant(string $id): bool
    {
        return (bool) $this->db->fetchOne('SELECT 1 FROM owner_account a WHERE a.outsourcer AND (a.owner_id=? OR EXISTS(SELECT 1 FROM account_member m WHERE m.account_id=a.owner_id AND m.user_id=?))', [$id, $id]);
    }

    /** @return array<string,mixed> */
    public function __invoke(string $id, bool $verified, string $search = '', int $page = 1, string $filter = '', string $employee = '', string $client = ''): array
    {
        $participant = $this->participant($id);
        $locked = !$verified && $participant;
        $manager = $verified && $this->db->fetchOne('SELECT outsourcer FROM owner_account WHERE owner_id=?', [$id]);
        $rows = [];
        $stats = ['clients' => 0, 'companies' => 0, 'expiring' => 0, 'vacant' => 0];
        if ($verified) {
            $sql = <<<'SQL'
                WITH visible AS (
                    SELECT s.id,s.company_id,co.name,coalesce(o.display_name,u.email) AS client,c.client_id,
                        CASE WHEN c.partner_id=:id THEN s.permission ELSE a.permission END AS permission,
                        a.permission AS assigned,c.suspended,c.partner_id,c.expires_at,c.consent_id,c.version,
                        (((c.expires_at AT TIME ZONE current_setting('TimeZone')) AT TIME ZONE 'Europe/Moscow')::date-1)::text AS until,
                        coalesce(c.expires_at<=clock_timestamp(),false) AS expired,
                        coalesce(c.expires_at>now() AND c.expires_at<=now()+interval '7 days',false) AS expiring,
                        c.partner_id=:id AS manageable,
                        c.partner_id=:id AND NOT EXISTS(SELECT 1 FROM partner_assignment x WHERE x.scope_id=s.id) AS vacant
                    FROM partner_scope s JOIN partner_contract c USING(client_id)
                    JOIN owner_account p ON p.owner_id=c.partner_id AND p.outsourcer
                    JOIN owner_account o ON o.owner_id=c.client_id
                    JOIN companies co ON co.id=s.company_id AND co.account_id=s.client_id AND co.user_id=s.client_id AND co.deletion_requested_at IS NULL
                    JOIN "user" u ON u.id=c.client_id
                    LEFT JOIN partner_assignment a ON a.scope_id=s.id AND a.employee_id=:id
                    WHERE (c.partner_id=:id OR (a.employee_id=:id AND NOT c.suspended AND (c.expires_at IS NULL OR c.expires_at>clock_timestamp())
                        AND EXISTS(SELECT 1 FROM account_member m WHERE m.user_id=:id AND m.account_id=c.partner_id)))
                )
                SQL;
            $stats = $this->db->fetchAssociative($sql.' SELECT count(DISTINCT client_id) AS clients,count(*) AS companies,count(*) FILTER(WHERE expiring) AS expiring,count(*) FILTER(WHERE vacant) AS vacant FROM visible', ['id' => $id]);
            $where = match ($filter) {
                'expiring','vacant','expired','suspended' => $filter,
                'active' => 'NOT expired AND NOT suspended',
                default => 'true',
            };
            $params = ['id' => $id, 'search' => '%'.$search.'%', 'skip' => ($page - 1) * 50];
            if (\Ramsey\Uuid\Uuid::isValid($employee)) {
                $where .= ' AND manageable AND EXISTS(SELECT 1 FROM partner_assignment x WHERE x.scope_id=v.id AND x.employee_id=:employee)';
                $params['employee'] = $employee;
            }
            $rows = $this->db->fetchAllAssociative($sql.", filtered AS (
                SELECT * FROM visible v WHERE (name ILIKE :search OR client ILIKE :search) AND $where
                ), selected AS (SELECT client,client_id FROM filtered GROUP BY client,client_id ORDER BY client,client_id LIMIT 51 OFFSET :skip)
                SELECT f.* FROM filtered f JOIN selected USING(client_id,client) ORDER BY client,client_id,name,id", $params);
        }
        $ids = array_unique(array_column($rows, 'client_id'));
        $more = count($ids) > 50;
        if ($more) {
            $last = end($ids);
            $rows = array_values(array_filter($rows, static fn (array $r) => $r['client_id'] !== $last));
        }
        foreach ($rows as $index => $row) {
            if (!$row['manageable']) {
                unset($rows[$index]['consent_id'],$rows[$index]['version']);
            }
        }
        $assignments = [];
        $scopes = array_column(array_filter($rows, static fn (array $r) => $r['manageable']), 'id');
        if ($scopes) {
            foreach ($this->db->fetchAllAssociative('SELECT scope_id,employee_id,permission FROM partner_assignment WHERE scope_id IN (?)', [$scopes], [\Doctrine\DBAL\ArrayParameterType::STRING]) as $item) {
                $assignments[$item['scope_id']][$item['employee_id']] = $item['permission'];
            }
        }
        $history = <<<'SQL'
            SELECT h.event,h.recorded_at,CASE WHEN left(h.event,6)='admin_' THEN NULL ELSE u.email END AS actor,
                e.email AS employee,co.name,h.client_id
            FROM partner_history h LEFT JOIN "user" u ON u.id=h.actor_id LEFT JOIN "user" e ON e.id=h.employee_id
            LEFT JOIN companies co ON co.id=h.company_id AND co.account_id=h.client_id
            SQL;

        $events = [];
        if ($manager) {
            $sql = $history.<<<'SQL'

                AND co.user_id=h.client_id AND co.deletion_requested_at IS NULL
                AND EXISTS (SELECT 1 FROM partner_scope s JOIN partner_contract k USING(client_id)
                    WHERE s.company_id=h.company_id AND s.client_id=h.client_id AND k.partner_id=h.partner_id)
                WHERE h.partner_id=?
                SQL;
            $params = [$id];
            if (\Ramsey\Uuid\Uuid::isValid($client)) {
                $sql .= ' AND h.client_id=?';
                $params[] = $client;
            }
            $events = $this->db->fetchAllAssociative($sql.' ORDER BY h.id DESC LIMIT 50', $params);
        }

        $inbox = $verified ? $this->db->fetchAllAssociative(<<<'SQL'
            SELECT i.digest,p.email,i.kind,i.suggestion,i.expires_at,false AS expired
            FROM partner_invite i JOIN "user" p ON p.id=i.partner_id
            JOIN owner_account o ON o.owner_id=p.id AND o.outsourcer
            WHERE i.email=(SELECT email FROM "user" WHERE id=?) AND p.id<>? AND i.expires_at>now()
            ORDER BY i.expires_at DESC
            SQL, [$id, $id]) : [];
        $outgoing = null;
        $proposals = [];
        if ($verified) {
            $pending = $this->db->fetchAllAssociative(<<<'SQL'
                SELECT r.id,r.client_id,r.client_email,r.partner_email,r.expires_at,
                    ((r.valid_until AT TIME ZONE 'Europe/Moscow')::date-1)::text AS until,
                    (SELECT count(*) FROM json_each_text(r.permissions) WHERE value='read') AS readers,
                    (SELECT count(*) FROM json_each_text(r.permissions) WHERE value='write') AS writers
                FROM partner_proposal r JOIN "user" c ON c.id=r.client_id JOIN "user" p ON p.id=r.partner_id
                WHERE r.expires_at>now() AND (r.client_id=? OR
                    (r.partner_id=? AND p.email=r.partner_email AND c.email=r.client_email))
                ORDER BY r.expires_at
                SQL, [$id, $manager ? $id : null]);
            foreach ($pending as $item) {
                $own = $item['client_id'] === $id;
                $item['email'] = $own ? $item['partner_email'] : $item['client_email'];
                unset($item['client_id'], $item['partner_email'], $item['client_email']);
                if ($own) {
                    $outgoing = $item;
                } else {
                    $proposals[] = $item;
                }
            }
        }

        return [
            'participant' => $participant, 'verified' => $verified, 'inbox' => $inbox, 'outgoing' => $outgoing, 'proposals' => $proposals,
            'actor' => $id, 'locked' => $locked, 'manager' => $manager, 'stats' => $stats, 'page' => $page, 'more' => $more,
            'clients' => $rows, 'assignments' => $assignments,
            'team' => $manager ? $this->db->fetchAllKeyValue('SELECT id,email FROM "user" WHERE id=? OR id IN (SELECT user_id FROM account_member WHERE account_id=?) ORDER BY email', [$id, $id]) : [],
            'invites' => $manager ? $this->db->fetchAllAssociative('SELECT digest,email,kind,expires_at,suggestion,expires_at<=now() AS expired FROM partner_invite WHERE partner_id=? ORDER BY expires_at DESC', [$id]) : [],
            'companies' => $this->db->fetchAllKeyValue('SELECT id,name FROM companies WHERE account_id=? AND user_id=? AND deletion_requested_at IS NULL ORDER BY name', [$id, $id]),
            'contract' => $this->db->fetchAssociative('SELECT c.consent_id,c.version,u.email,c.suspended,c.expires_at,coalesce(c.expires_at<=now(),false) AS expired,(((c.expires_at AT TIME ZONE current_setting(\'TimeZone\')) AT TIME ZONE \'Europe/Moscow\')::date-1)::text AS until FROM partner_contract c JOIN "user" u ON u.id=c.partner_id WHERE client_id=?', [$id]) ?: null,
            'scopes' => $this->db->fetchAllAssociative('SELECT s.id,s.company_id,co.name,s.permission,string_agg(u.email, ? ORDER BY u.email) AS employees FROM partner_scope s JOIN companies co ON co.id=s.company_id AND co.account_id=s.client_id AND co.user_id=s.client_id AND co.deletion_requested_at IS NULL LEFT JOIN partner_assignment a ON a.scope_id=s.id LEFT JOIN "user" u ON u.id=a.employee_id WHERE s.client_id=? GROUP BY s.id,co.name', [', ', $id]),
            'history' => $this->db->fetchAllAssociative($history.' WHERE h.client_id=? ORDER BY h.id DESC LIMIT 50', [$id]),
            'events' => $events,
        ];
    }
}
