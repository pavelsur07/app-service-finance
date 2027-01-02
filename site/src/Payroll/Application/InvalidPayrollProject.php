<?php

declare(strict_types=1);

namespace App\Payroll\Application;

final class InvalidPayrollProject extends \DomainException
{
    public function __construct(public readonly string $employeeId, public readonly string $field, public readonly string $projectId)
    {
        parent::__construct('Выберите конкретный проект. Для общих сумм есть проект „Общий“');
    }
}
