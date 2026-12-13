<?php

declare(strict_types=1);

namespace App\Company\Application;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;

final readonly class ManageAccountAction
{
    public function __construct(private Connection $db)
    {
    }

    public function __invoke(string $id, string $mode, ?string $actor = null, ?int $version = null, ?string $name = null, ?string $reason = null): bool
    {
        return $this->db->transactional(function () use ($id, $mode, $actor, $version, $name, $reason): bool {
            $row = $this->db->fetchAssociative('SELECT version,outsourcer,display_name FROM owner_account WHERE owner_id=? FOR UPDATE', [$id]);
            if (!$row || (null !== $version && $version !== $row['version'])) {
                return false;
            }
            $enabled = match ($mode) {
                'enable' => true,
                'suspend' => false,
                'rename' => $row['outsourcer'],
                default => throw new \InvalidArgumentException(),
            };
            $name = null === $actor ? $row['display_name'] : $name;
            if ($enabled === $row['outsourcer'] && $name === $row['display_name']) {
                return true;
            }
            $event = $enabled === $row['outsourcer'] ? 'admin_rename' : 'admin_'.$mode;
            $this->db->executeStatement('UPDATE owner_account SET outsourcer=?, display_name=?, version=version+1 WHERE owner_id=?', [(int) $enabled, $name, $id]);
            $this->db->executeStatement('INSERT INTO partner_history (id,actor_id,partner_id,event,recorded_at,reason) VALUES (?,?,?,?,CURRENT_TIMESTAMP,?)', [Uuid::uuid7()->toString(), $actor ?? $id, $id, $event, $reason]);

            return true;
        });
    }
}
