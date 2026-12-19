<?php

declare(strict_types=1);

namespace App\MarketplaceRawFacts\Facade;

use App\MarketplaceRawFacts\Application\DTO\SourceFactRecord;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriod;
use App\MarketplaceRawFacts\Application\DTO\SourcePeriodFact;
use Doctrine\DBAL\Connection;
use Webmozart\Assert\Assert;

final readonly class MarketplaceRawFactsFacade implements MarketplaceRawFactsFacadeInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @companyScopeExempt переводчик обходит периоды всех компаний (cron)
     */
    public function periods(string $resourceType, ?string $companyId = null): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT company_id, connection_ref, period_key, current_revision FROM sf_period
             WHERE resource_type = :resource'.(null === $companyId ? '' : ' AND company_id = :company').' ORDER BY company_id, connection_ref, period_key',
            ['resource' => $resourceType] + (null === $companyId ? [] : ['company' => $companyId]),
        );

        return array_map(
            static fn (array $row): SourcePeriod => new SourcePeriod((string) $row['company_id'], (string) $row['connection_ref'], (string) $row['period_key'], (int) $row['current_revision']),
            $rows,
        );
    }

    public function activeFacts(string $companyId, string $connectionRef, string $resourceType, string $periodKey): array
    {
        Assert::uuid($companyId);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT f.source_key, f.payload::text AS payload
             FROM sf_fact f
             JOIN sf_period p ON p.company_id = f.company_id AND p.connection_ref = f.connection_ref
                  AND p.resource_type = f.resource_type AND p.period_key = f.period_key
             WHERE f.company_id = :company AND f.connection_ref = :connection AND f.resource_type = :resource AND f.period_key = :period
               AND f.first_revision <= p.current_revision AND f.last_seen_revision >= p.current_revision
             ORDER BY f.source_key',
            ['company' => $companyId, 'connection' => $connectionRef, 'resource' => $resourceType, 'period' => $periodKey],
        );

        return self::records($rows);
    }

    public function activeFactsInRange(string $companyId, string $resourceType, string $fromKey, string $toKey): array
    {
        Assert::uuid($companyId);
        $rows = $this->connection->fetchAllAssociative(
            // от sf_period: в sf_fact индекс начинается с (company_id, connection_ref, …) — по периоду точечно
            'SELECT f.connection_ref, f.period_key, f.source_key, f.payload::text AS payload
             FROM sf_period p
             JOIN sf_fact f ON f.company_id = p.company_id AND f.connection_ref = p.connection_ref
                  AND f.resource_type = p.resource_type AND f.period_key = p.period_key
             WHERE p.company_id = :company AND p.resource_type = :resource AND p.period_key BETWEEN :from AND :to
               AND f.first_revision <= p.current_revision AND f.last_seen_revision >= p.current_revision
             ORDER BY f.connection_ref, f.period_key, f.source_key',
            ['company' => $companyId, 'resource' => $resourceType, 'from' => $fromKey, 'to' => $toKey],
        );

        return array_map(
            static function (array $row): SourcePeriodFact {
                $record = self::records([$row])[0];

                return new SourcePeriodFact((string) $row['connection_ref'], (string) $row['period_key'], $record->sourceKey, $record->payload);
            },
            $rows,
        );
    }

    /** @companyScopeExempt только общие справочники источников */
    public function latestReferenceFacts(string $resourceType): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "WITH snapshot AS (
                 SELECT p.company_id, p.connection_ref, p.resource_type, p.period_key, p.current_revision
                 FROM sf_period p
                 LEFT JOIN sf_batch b ON b.company_id = p.company_id AND b.connection_ref = p.connection_ref
                      AND b.resource_type = p.resource_type AND b.period_key = p.period_key
                      AND b.revision = p.current_revision AND b.status = 'applied'
                 WHERE p.resource_type = :resource AND p.period_key = 'ref' AND p.fact_count > 0
                 ORDER BY b.details COLLATE \"C\" DESC NULLS LAST, p.updated_at DESC, p.company_id, p.connection_ref LIMIT 1
             )
             SELECT f.source_key, f.payload::text AS payload FROM sf_fact f
             JOIN snapshot s ON s.company_id = f.company_id AND s.connection_ref = f.connection_ref
                  AND s.resource_type = f.resource_type AND s.period_key = f.period_key
             WHERE f.first_revision <= s.current_revision AND f.last_seen_revision >= s.current_revision
             ORDER BY f.source_key",
            ['resource' => $resourceType],
        );

        return self::records($rows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<SourceFactRecord>
     */
    private static function records(array $rows): array
    {
        return array_map(
            static function (array $row): SourceFactRecord {
                $payload = json_decode((string) $row['payload'], true, 512, \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
                Assert::isArray($payload);

                /* @var array<string, mixed> $payload */
                return new SourceFactRecord((string) $row['source_key'], $payload);
            },
            $rows,
        );
    }
}
