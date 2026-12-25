<?php

declare(strict_types=1);

namespace App\Payroll\Facade;

interface PayrollFacadeInterface
{
    public function hasPostedSheet(string $companyId): bool;
}
