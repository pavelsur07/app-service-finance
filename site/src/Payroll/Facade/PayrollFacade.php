<?php

declare(strict_types=1);

namespace App\Payroll\Facade;

use Doctrine\DBAL\Connection;

final readonly class PayrollFacade implements PayrollFacadeInterface
{
    public function __construct(private Connection $db)
    {
    }

    public function hasPostedSheet(string $companyId): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM (
            SELECT DISTINCT ON (period) document_id FROM payroll_revision
            WHERE company_id=? ORDER BY period, version DESC
        ) current_sheets WHERE document_id IS NOT NULL LIMIT 1', [$companyId]);
    }
}
