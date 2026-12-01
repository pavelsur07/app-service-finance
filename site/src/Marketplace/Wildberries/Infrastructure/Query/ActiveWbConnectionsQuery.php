<?php

declare(strict_types=1);

namespace App\Marketplace\Wildberries\Infrastructure\Query;

use Doctrine\DBAL\Connection;

/**
 * DBAL Query: получение активных WB-подключений для ночной синхронизации.
 * Возвращает массивы (не Entity) — Fast Read по правилам проекта.
 */
final class ActiveWbConnectionsQuery
{
    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * Все активные seller-подключения, включая те, чей ключ WB перестал
     * приниматься. Для диагностики и потребителей, которые к API не ходят.
     *
     * @return list<array{id: string, connection_id: string, company_id: string}>
     */
    public function execute(?string $companyId = null, ?string $connectionId = null): array
    {
        return $this->fetch($companyId, $connectionId, false);
    }

    /**
     * Подключения, по которым есть смысл ходить в WB API: без `auth_status =
     * failed`. Ключ, на который WB отвечает 401, не оживёт от повтора, а каждый
     * запуск планировщика ставил бы по дню в очередь и падал. Подключение
     * возвращается сюда, когда ключ обновлён (`registerAuthSuccess`).
     *
     * @return list<array{id: string, connection_id: string, company_id: string}>
     */
    public function executeSyncable(?string $companyId = null, ?string $connectionId = null): array
    {
        return $this->fetch($companyId, $connectionId, true);
    }

    /**
     * @return list<array{id: string, connection_id: string, company_id: string}>
     */
    private function fetch(?string $companyId, ?string $connectionId, bool $syncableOnly): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('mc.id', 'mc.id AS connection_id', 'mc.company_id')
            ->from('marketplace_connections', 'mc')
            ->where('mc.marketplace = :marketplace')
            ->andWhere('mc.is_active = true')
            ->andWhere('mc.connection_type = :connectionType')
            ->setParameter('marketplace', 'wildberries')
            ->setParameter('connectionType', 'seller')
            ->orderBy('mc.created_at', 'ASC');

        if (null !== $companyId) {
            $qb->andWhere('mc.company_id = :companyId')->setParameter('companyId', $companyId);
        }

        if (null !== $connectionId) {
            $qb->andWhere('mc.id = :connectionId')->setParameter('connectionId', $connectionId);
        }

        if ($syncableOnly) {
            $qb->andWhere('mc.auth_status <> :failed')->setParameter('failed', 'failed');
        }

        /** @var list<array{id: string, connection_id: string, company_id: string}> $result */
        $result = $qb->executeQuery()->fetchAllAssociative();

        return $result;
    }
}
