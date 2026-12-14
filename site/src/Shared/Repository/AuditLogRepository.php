<?php

declare(strict_types=1);

namespace App\Shared\Repository;

use App\Shared\Entity\AuditLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;

class AuditLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AuditLog::class);
    }

    /**
     * @param list<string> $entityIds
     *
     * @return array<string, list<array{second: string, diff: ?array<string, mixed>}>>
     */
    public function latestChangesForEntities(string $companyId, string $entityClass, array $entityIds, int $limit): array
    {
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            <<<'SQL'
                SELECT ids.id, floor(extract(epoch FROM a.created_at))::text AS second, a.diff
                FROM json_array_elements_text(CAST(:ids AS json)) AS ids(id)
                CROSS JOIN LATERAL (
                    SELECT created_at, diff FROM audit_log
                    WHERE company_id = :company AND entity_class = :class AND entity_id = ids.id
                    ORDER BY created_at DESC LIMIT :limit
                ) a
                ORDER BY ids.id, a.created_at DESC
                SQL,
            [
                'ids' => json_encode($entityIds, \JSON_THROW_ON_ERROR),
                'company' => $companyId,
                'class' => $entityClass,
                'limit' => $limit,
            ],
            ['limit' => \Doctrine\DBAL\ParameterType::INTEGER],
        );
        $grouped = [];
        foreach ($rows as $row) {
            /** @var ?array<string, mixed> $diff */
            $diff = null === $row['diff'] ? null : json_decode((string) $row['diff'], true, flags: \JSON_THROW_ON_ERROR);
            $grouped[(string) $row['id']][] = ['second' => (string) $row['second'], 'diff' => $diff];
        }

        return $grouped;
    }

    /**
     * @return Pagerfanta<AuditLog>
     */
    public function paginateForEntityClass(string $companyId, string $entityClass, int $page, int $perPage): Pagerfanta
    {
        $qb = $this->createQueryBuilder('al')
            ->andWhere('al.companyId = :companyId')
            ->andWhere('al.entityClass = :entityClass')
            ->setParameter('companyId', $companyId)
            ->setParameter('entityClass', $entityClass)
            ->orderBy('al.createdAt', \SortDirection::Descending);

        $pager = new Pagerfanta(new QueryAdapter($qb));
        $pager->setMaxPerPage($perPage);
        $pager->setAllowOutOfRangePages(true);
        $pager->setCurrentPage(max(1, $page));

        return $pager;
    }
}
