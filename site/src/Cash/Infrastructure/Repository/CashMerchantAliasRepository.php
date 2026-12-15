<?php

declare(strict_types=1);

namespace App\Cash\Infrastructure\Repository;

use Doctrine\DBAL\Connection;

final readonly class CashMerchantAliasRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return list<array{normalized_name: string, display_name: string, counterparty_id: string}> */
    public function listForCompany(string $companyId): array
    {
        /** @var list<array{normalized_name: string, display_name: string, counterparty_id: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT normalized_name, display_name, counterparty_id FROM cash_merchant_alias
             WHERE company_id = :company ORDER BY normalized_name, counterparty_id',
            ['company' => $companyId],
        );

        return $rows;
    }

    public function link(string $companyId, string $key, string $label, string $counterpartyId): void
    {
        $this->connection->executeStatement(
            'INSERT INTO cash_merchant_alias (company_id, normalized_name, display_name, counterparty_id)
             VALUES (:company, :key, :label, :counterparty) ON CONFLICT DO NOTHING',
            ['company' => $companyId, 'key' => $key, 'label' => $label, 'counterparty' => $counterpartyId],
        );
    }

    public function unlink(string $companyId, string $key, string $counterpartyId): void
    {
        $this->connection->executeStatement(
            'DELETE FROM cash_merchant_alias WHERE company_id = :company AND normalized_name = :key AND counterparty_id = :counterparty',
            ['company' => $companyId, 'key' => $key, 'counterparty' => $counterpartyId],
        );
    }
}
