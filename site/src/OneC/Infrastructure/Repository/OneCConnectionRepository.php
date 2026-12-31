<?php

declare(strict_types=1);

namespace App\OneC\Infrastructure\Repository;

use App\OneC\Application\DTO\PackagePart;
use App\OneC\Application\DTO\PackageSummary;
use App\OneC\Entity\OneCBankAccount;
use App\OneC\Entity\OneCConnection;
use App\OneC\Entity\OneCOrganization;
use App\OneC\Exception\ConnectionNotFoundException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * Подключение принадлежит компании: каждый запрос сужен компанией.
 */
final readonly class OneCConnectionRepository
{
    private const MAX_PACKAGES = 20;
    private const MAX_PARTS_SHOWN = 100;
    private const MAX_WARNINGS_SHOWN = 20;
    private const MAX_WARNING_LENGTH = 500;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<OneCConnection> */
    public function listForCompany(string $companyId): array
    {
        return $this->em->getRepository(OneCConnection::class)->findBy(['companyId' => $companyId], ['name' => 'ASC']);
    }

    /** @return list<array<string,mixed>> */
    public function discrepancies(string $companyId, string $connectionId, int $page = 1): array
    {
        return $this->em->getConnection()->fetchAllAssociative(<<<'SQL'
            WITH entries AS (
                SELECT m.guid, m.organization_guid, m.package_id, m.issue, m.source_date, m.received, m.applied,
                    'open' AS state, false AS reversible, m.snapshot_at AS stamp
                FROM onec_movement m WHERE m.connection_id = :id AND m.issue IS NOT NULL
                UNION ALL
                SELECT d.guid, d.organization_guid, d.package_id, d.action, (d.changes->'source'->>'date')::date,
                    d.changes->'source', jsonb_build_object('amount', d.changes->'before'->>'amount', 'date', d.changes->'before'->>'occurred_at'),
                    'resolved', m.package_id = d.package_id AND m.issue IS NULL AND d.action NOT IN ('keep', 'undo')
                        AND NOT EXISTS (SELECT 1 FROM onec_decision u WHERE u.connection_id = d.connection_id
                            AND u.organization_guid = d.organization_guid AND u.guid = d.guid AND u.package_id = d.package_id AND u.action = 'undo'),
                    d.decided_at
                FROM onec_decision d JOIN onec_movement m USING (connection_id, organization_guid, guid)
                WHERE d.connection_id = :id AND d.action IN ('updated', 'restored', 'deactivated', 'apply', 'keep', 'cancel', 'undo')
            )
            SELECT m.guid, m.organization_guid, m.package_id, m.issue, m.source_date, m.state, m.reversible,
                m.received->>'amount' AS amount, m.received->>'currency' AS currency,
                (m.received->>'active')::boolean AS active, m.received->>'direction' AS direction, m.received->>'bank' AS bank,
                m.applied->>'amount' AS base_amount, m.applied->>'date' AS base_date, c.base_id
            FROM entries m JOIN onec_connection c ON c.id = :id AND c.company_id = :company
            ORDER BY m.state, m.stamp DESC, m.guid, m.package_id, m.issue LIMIT 100 OFFSET CAST(:offset AS integer)
            SQL, ['company' => $companyId, 'id' => $connectionId, 'offset' => ($page - 1) * 100]);
    }

    /** Подключение с самой свежей загрузкой; без загрузок — первое по названию. */
    public function findFreshestForCompany(string $companyId): ?OneCConnection
    {
        $connection = $this->em->createQueryBuilder()->select('c')->from(OneCConnection::class, 'c')
            ->addSelect('CASE WHEN c.lastSuccessAt IS NULL THEN 1 ELSE 0 END AS HIDDEN neverLoaded')
            ->where('c.companyId = :company')->setParameter('company', $companyId)
            ->orderBy('neverLoaded')->addOrderBy('c.lastSuccessAt', \SortDirection::Descending)->addOrderBy('c.name')
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $connection instanceof OneCConnection ? $connection : null;
    }

    public function getForCompany(string $connectionId, string $companyId): OneCConnection
    {
        return $this->forCompany($connectionId, $companyId, LockMode::NONE);
    }

    /** Для смены токена и статуса: внутри транзакции вызывающего. */
    public function lockForCompany(string $connectionId, string $companyId): OneCConnection
    {
        return $this->forCompany($connectionId, $companyId, LockMode::PESSIMISTIC_WRITE);
    }

    /** @return list<OneCOrganization> */
    public function organizations(OneCConnection $connection): array
    {
        return $this->em->getRepository(OneCOrganization::class)->findBy(['connection' => $connection], ['present' => 'DESC', 'name' => 'ASC']);
    }

    /** @return list<OneCBankAccount> */
    public function bankAccounts(OneCConnection $connection): array
    {
        return $this->em->getRepository(OneCBankAccount::class)->findBy(['connection' => $connection], ['present' => 'DESC', 'number' => 'ASC']);
    }

    public function organization(OneCConnection $connection, string $guid): ?OneCOrganization
    {
        return Uuid::isValid($guid) ? $this->em->find(OneCOrganization::class, ['connection' => $connection->id, 'guid' => Uuid::fromString($guid)->toString()]) : null;
    }

    /**
     * Период последней выгрузки каждого вида.
     *
     * @return array<string, array{from: string, to: string}>
     */
    public function lastPeriods(OneCConnection $connection): array
    {
        $periods = [];
        foreach ($this->em->getConnection()->fetchAllAssociative(
            'SELECT DISTINCT ON (kind) kind, period_from, period_to FROM onec_package WHERE connection_id = ? ORDER BY kind, received_at DESC',
            [$connection->id],
        ) as $row) {
            $periods[$row['kind']] = ['from' => $row['period_from'], 'to' => $row['period_to']];
        }

        return $periods;
    }

    /**
     * Последние выгрузки: число частей считает SQL, частей и предупреждений
     * в выборке не больше MAX_PARTS_SHOWN / MAX_WARNINGS_SHOWN на выгрузку.
     *
     * @return list<PackageSummary>
     */
    public function packages(OneCConnection $connection, ?string $kind = null): array
    {
        $db = $this->em->getConnection();
        $params = ['c' => $connection->id];
        $condition = '';
        if (null !== $kind) {
            $params['kind'] = $kind;
            $condition = ' AND kind = :kind';
        }
        $recent = 'SELECT package_id FROM onec_package WHERE connection_id = :c'.$condition.' GROUP BY package_id ORDER BY MAX(received_at) DESC LIMIT '.self::MAX_PACKAGES;
        $rows = $db->fetchAllAssociative(
            'SELECT id, package_id, part, parts_total, kind, period_from, period_to, document_count, byte_size, received_at, received, import_result, balances
             FROM (SELECT id, package_id, part, parts_total, kind, period_from, period_to, document_count, byte_size, received_at, import_result, CASE WHEN part = 1 THEN balances END AS balances,
                     ROW_NUMBER() OVER (PARTITION BY package_id ORDER BY part) AS n, COUNT(*) OVER (PARTITION BY package_id) AS received
                   FROM onec_package WHERE connection_id = :c AND package_id IN ('.$recent.')) p
             WHERE n <= '.self::MAX_PARTS_SHOWN.' ORDER BY received_at DESC, part',
            $params,
        );
        $warnings = [];
        foreach ($db->fetchAllAssociative(
            'SELECT package_id, warning FROM (
                 SELECT p.package_id, left(CASE jsonb_typeof(w) WHEN \'string\' THEN w #>> \'{}\' ELSE w::text END, '.self::MAX_WARNING_LENGTH.') AS warning,
                     ROW_NUMBER() OVER (PARTITION BY p.package_id ORDER BY p.part) AS n
                 FROM onec_package p CROSS JOIN LATERAL jsonb_array_elements(p.warnings) w
                 WHERE p.connection_id = :c AND p.package_id IN ('.$recent.')) x
             WHERE n <= '.self::MAX_WARNINGS_SHOWN,
            $params,
        ) as $row) {
            $warnings[$row['package_id']][$row['warning']] = true;
        }
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['package_id']] ??= ['row' => $row, 'parts' => []];
            if (1 === $row['part']) {
                $groups[$row['package_id']]['row'] = $row;
            }
            $groups[$row['package_id']]['parts'][] = new PackagePart($row['id'], $row['part'], $row['document_count'], $row['byte_size'], new \DateTimeImmutable($row['received_at']));
        }

        return array_values(array_map(static function (array $group) use ($warnings): PackageSummary {
            $row = $group['row'];
            usort($group['parts'], static fn (PackagePart $a, PackagePart $b): int => $a->part <=> $b->part);

            return new PackageSummary($row['package_id'], $row['kind'], $row['period_from'], $row['period_to'], $row['parts_total'], $row['received'], $group['parts'], array_keys($warnings[$row['package_id']] ?? []),
                json_decode($row['import_result'] ?? 'null', true, flags: \JSON_THROW_ON_ERROR),
                array_column(json_decode($row['balances'] ?? '[]', true, flags: \JSON_THROW_ON_ERROR), null, 'bank_account_guid'));
        }, $groups));
    }

    /**
     * Сырая часть подключения компании.
     *
     * @return array{path: string, filename: string}|null
     */
    public function findRawPart(string $partId, string $companyId): ?array
    {
        return $this->rawPart($partId, $companyId);
    }

    /**
     * @companyScopeExempt админка под ROLE_ADMIN (firewall admin) скачивает сырьё любой компании для разбора обращений
     *
     * @return array{path: string, filename: string}|null
     */
    public function findRawPartAnyCompany(string $partId): ?array
    {
        return $this->rawPart($partId, null);
    }

    /** @return array{path: string, filename: string}|null */
    private function rawPart(string $partId, ?string $companyId): ?array
    {
        if (!Uuid::isValid($partId)) {
            return null;
        }
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT p.storage_path, p.package_id, p.part FROM onec_package p JOIN onec_connection c ON c.id = p.connection_id
             WHERE p.id = ? AND (CAST(? AS uuid) IS NULL OR c.company_id = ?)',
            [$partId, $companyId, $companyId],
        );

        return false === $row ? null : ['path' => $row['storage_path'], 'filename' => \sprintf('onec-%s-%d.json', $row['package_id'], $row['part'])];
    }

    private function forCompany(string $connectionId, string $companyId, LockMode $lock): OneCConnection
    {
        $connection = Uuid::isValid($connectionId)
            ? $this->em->createQueryBuilder()->select('c')->from(OneCConnection::class, 'c')
                ->where('c.id = :id AND c.companyId = :company')->setParameter('id', $connectionId)->setParameter('company', $companyId)
                ->getQuery()->setLockMode($lock)->getOneOrNullResult()
            : null;
        if (!$connection instanceof OneCConnection) {
            throw new ConnectionNotFoundException('Подключение не найдено.');
        }

        return $connection;
    }
}
