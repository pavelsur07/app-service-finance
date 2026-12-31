<?php

declare(strict_types=1);

namespace App\OneC\MessageHandler;

use App\OneC\Message\ImportPackage;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final readonly class ImportFailureSubscriber implements EventSubscriberInterface
{
    public function __construct(private Connection $db, private LoggerInterface $logger)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => ['onFailure', -110]];
    }

    public function onFailure(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof ImportPackage || $event->willRetry()) {
            return;
        }
        try {
            $this->db->executeStatement(<<<'SQL'
                WITH failed AS (
                UPDATE onec_package p
                SET import_result = '{"error":"Не удалось обработать пакет.","code":"processing_failed"}'::jsonb
                FROM onec_connection c WHERE c.id = p.connection_id AND c.company_id = ?
                AND p.connection_id = ? AND p.package_id = ? AND p.part = 1 AND p.import_result IS NULL
                RETURNING p.connection_id, p.package_id, p.kind, p.organization_guids
                )
                INSERT INTO onec_exchange (connection_id, organization_guid, kind, package_id, result)
                SELECT f.connection_id, o.guid, f.kind, f.package_id, '{"success":false,"code":"processing_failed"}'::jsonb
                FROM failed f JOIN onec_organization o ON f.connection_id = o.connection_id
                  AND jsonb_exists(f.organization_guids, o.guid::text)
                ORDER BY o.guid
                ON CONFLICT (connection_id, organization_guid, kind) DO UPDATE
                SET package_id = excluded.package_id, result = excluded.result
                SQL, [$message->companyId, $message->connectionId, $message->packageId]);
        } catch (\Throwable) {
            $this->logger->warning('Не удалось записать статус сбоя импорта 1С.', [
                'connection_id' => $message->connectionId, 'package_id' => $message->packageId,
            ]);
        }
    }
}
