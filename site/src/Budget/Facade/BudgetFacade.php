<?php

declare(strict_types=1);

namespace App\Budget\Facade;

use Doctrine\DBAL\Connection;

final readonly class BudgetFacade
{
    public function __construct(private Connection $db)
    {
    }

    /** @return list<string> Использованные в плане статьи без раскрытия вариантов и сумм. */
    public function plannedCategoryIds(string $companyId, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->db->fetchFirstColumn('SELECT DISTINCT l.pl_category_id FROM budget_lines l JOIN budget_versions v ON v.id=l.version_id AND v.company_id=l.company_id WHERE l.company_id=? AND v.status<>\'archived\' AND l.amount<>0 AND l.month BETWEEN ? AND ?', [$companyId, $from->format('Y-m-d'), $to->format('Y-m-d')]);
    }
}
