<?php

declare(strict_types=1);

namespace App\OneC\Application;

use App\OneC\Entity\OneCConnection;
use App\OneC\Entity\OneCOrganization;
use App\OneC\Exception\ConnectionNotFoundException;
use App\OneC\Infrastructure\Repository\OneCConnectionRepository;
use App\Shared\Entity\AuditLog;
use App\Shared\Enum\AuditLogAction;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SetAutoExchangeAction
{
    public function __construct(private EntityManagerInterface $em, private OneCConnectionRepository $connections)
    {
    }

    public function __invoke(string $connectionId, string $companyId, string $organizationGuid, string $kind, bool $allowed, string $actorUserId): void
    {
        $this->em->wrapInTransaction(function () use ($connectionId, $companyId, $organizationGuid, $kind, $allowed, $actorUserId): void {
            $connection = $this->connections->lockForCompany($connectionId, $companyId);
            $organization = $this->connections->organization($connection, $organizationGuid);
            if (!$organization instanceof OneCOrganization) {
                throw new ConnectionNotFoundException('Организация не найдена.');
            }
            $changed = $this->em->getConnection()->executeStatement(<<<'SQL'
                INSERT INTO onec_exchange AS e (connection_id, organization_guid, kind, enabled_at)
                VALUES (?, ?, ?, CASE WHEN ?::boolean THEN clock_timestamp() END)
                ON CONFLICT (connection_id, organization_guid, kind) DO UPDATE
                SET enabled_at = excluded.enabled_at, notified_at = NULL
                WHERE (e.enabled_at IS NULL) <> (excluded.enabled_at IS NULL)
                SQL, [$connectionId, $organizationGuid, $kind, $allowed ? 'true' : 'false']);
            if ($changed) {
                $this->em->persist(new AuditLog($companyId, OneCConnection::class, $connectionId, AuditLogAction::UPDATE,
                    ['organization' => $organizationGuid, 'kind' => $kind, 'auto_exchange' => $allowed], $actorUserId));
            }
        });
    }
}
