<?php

declare(strict_types=1);

namespace App\Company\Application;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final readonly class LinkAccountsAction
{
    public function __construct(private Connection $db)
    {
    }

    /** @return array{missing:int,invalid:int,total:int,creating:int,preview:list<array<string,mixed>>,snapshot:string} */
    public function report(): array
    {
        $totals = $this->db->fetchAssociative(<<<'SQL'
            SELECT count(*) AS total, count(*) FILTER(WHERE c.account_id IS NULL) AS missing,
                count(*) FILTER(WHERE c.account_id<>c.user_id) AS invalid,
                count(DISTINCT c.user_id) FILTER(WHERE c.account_id IS NULL AND a.owner_id IS NULL) AS creating,
                md5(coalesce(string_agg(c.id::text || c.user_id::text || (a.owner_id IS NULL)::text, ',' ORDER BY c.id)
                    FILTER(WHERE c.account_id IS NULL),'')) AS snapshot
            FROM companies c LEFT JOIN owner_account a ON a.owner_id=c.user_id
            SQL);
        \assert(false !== $totals);
        $preview = $this->db->fetchAllAssociative('SELECT u.email, count(*) AS companies, a.owner_id IS NULL AS creating FROM companies c JOIN "user" u ON u.id=c.user_id LEFT JOIN owner_account a ON a.owner_id=c.user_id WHERE c.account_id IS NULL GROUP BY u.email,a.owner_id ORDER BY u.email LIMIT 100');

        return ['missing' => $totals['missing'], 'invalid' => $totals['invalid'], 'total' => $totals['total'], 'creating' => $totals['creating'], 'preview' => $preview, 'snapshot' => $totals['snapshot']];
    }

    public function __invoke(int $count, ?string $snapshot = null, ?string $actor = null): ?int
    {
        return $this->db->transactional(function (Connection $db) use ($count, $snapshot, $actor): ?int {
            $locked = $db->fetchAssociative(<<<'SQL'
                SELECT array_to_string(array_agg(id ORDER BY id),',') AS ids,
                    md5(string_agg(id::text || user_id::text || creating::text, ',' ORDER BY id)) AS snapshot
                FROM (SELECT c.id,c.user_id,a.owner_id IS NULL AS creating
                    FROM companies c LEFT JOIN owner_account a ON a.owner_id=c.user_id
                    WHERE c.account_id IS NULL ORDER BY c.id FOR NO KEY UPDATE OF c) candidates
                SQL);
            $ids = $locked && $locked['ids'] ? explode(',', $locked['ids']) : [];
            if (count($ids) !== $count || (null !== $snapshot && (!$locked || $snapshot !== $locked['snapshot']))) {
                return null;
            }
            $changed = 0;
            foreach (array_chunk($ids, 100) as $batch) {
                $db->executeStatement('INSERT INTO owner_account(owner_id) SELECT DISTINCT user_id FROM companies WHERE id IN (?) ORDER BY user_id ON CONFLICT DO NOTHING', [$batch], [ArrayParameterType::STRING]);
                $changed += (int) $db->executeStatement('UPDATE companies SET account_id=user_id WHERE id IN (?) AND account_id IS NULL', [$batch], [ArrayParameterType::STRING]);
            }

            if ($changed > 0 && $locked) {
                $db->executeStatement(<<<'SQL'
                    INSERT INTO partner_history(id,actor_id,partner_id,event,recorded_at,reason)
                    SELECT gen_random_uuid(),coalesce(CAST(? AS uuid),user_id),user_id,?,clock_timestamp(),?||count(*)::text
                    FROM companies WHERE id=ANY(string_to_array(?,',')::uuid[]) GROUP BY user_id
                    SQL, [$actor, null === $actor ? 'system_link' : 'admin_link', sprintf('Снимок %s. Кандидатов %d. Привязано %d. У владельца ', $locked['snapshot'], $count, $changed), $locked['ids']]);
            }

            return $changed;
        });
    }
}
