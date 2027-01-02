<?php

declare(strict_types=1);

namespace App\Payroll\Application;

use App\Company\Facade\CompanyFacade;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Finance\Enum\PLFlow;
use App\Finance\Facade\PLCategoryFacade;
use Doctrine\DBAL\Connection;

final readonly class PayrollQuery
{
    public function __construct(private Connection $db, private CompanyFacade $companies, private FinancialResponsibilityCenterFacade $centers, private PLCategoryFacade $categories)
    {
    }

    /** @return array{categoryTree:list<array<string,mixed>>,projectTree:list<array{id:string,name:string,level:int,selectable:bool}>,categories:array<string,string>,projects:array<string,string>,centers:array<string,string>,pairs:array<string,array<string,true>>} */
    public function choices(string $companyId): array
    {
        $categories = $pairs = [];
        $tree = $this->categories->inputTree($companyId, PLFlow::EXPENSE);
        foreach ($tree as $row) {
            if ($row['selectable']) {
                $categories[$row['id']] = $row['name'];
            }
        }
        $projects = $this->companies->allocationProjects($companyId);
        foreach ($this->centers->getActivePairs($companyId) as $pair) {
            $pairs[$pair->responsibilityCenterId][$pair->projectDirectionId] = true;
        }

        return ['categoryTree' => $tree, 'projectTree' => $projects, 'categories' => $categories, 'projects' => array_column($projects, 'name', 'id'), 'centers' => array_column($this->centers->getActiveChoices($companyId), 'name', 'id'), 'pairs' => $pairs];
    }

    /** @return array<string,array<string,mixed>> */
    public function employees(string $companyId, ?string $employeeId = null): array
    {
        $employees = [];
        $sql = 'SELECT employee_id, profile, version FROM payroll_employee WHERE company_id=?';
        $params = [$companyId];
        if (null !== $employeeId) {
            $sql .= ' AND employee_id=?';
            $params[] = $employeeId;
        }
        foreach ($this->db->iterateAssociative($sql." ORDER BY profile->>'name', employee_id", $params) as $row) {
            $employees[$row['employee_id']] = ['version' => (int) $row['version']] + json_decode($row['profile'], true, 32, \JSON_THROW_ON_ERROR);
        }

        return $employees;
    }

    /** @return array{version:int,document:?string,lines:list<array<string,mixed>>,summary:array<string,mixed>} */
    public function sheet(string $companyId, string $month, ?int $version = null): array
    {
        $sql = 'SELECT version, document_id, snapshot FROM payroll_revision WHERE company_id=? AND period=?';
        $params = [$companyId, $month];
        if (null !== $version) {
            $sql .= ' AND version=?';
            $params[] = $version;
        }
        $row = $this->db->fetchAssociative($sql.' ORDER BY version DESC LIMIT 1', $params);
        if (!$row) {
            return ['version' => 0, 'document' => null, 'lines' => [], 'summary' => []];
        }

        /** @var array{lines:list<array<string,mixed>>,summary:array<string,mixed>} $snapshot */
        $snapshot = json_decode($row['snapshot'], true, 32, \JSON_THROW_ON_ERROR);

        return ['version' => (int) $row['version'], 'document' => $row['document_id']] + $snapshot;
    }

    /** @return list<array<string,mixed>> */
    public function history(string $companyId, string $month): array
    {
        return $this->db->fetchAllAssociative("SELECT version, document_id, created_at, snapshot->'summary'->>'total' AS total FROM payroll_revision WHERE company_id=? AND period=? ORDER BY version DESC", [$companyId, $month]);
    }
}
