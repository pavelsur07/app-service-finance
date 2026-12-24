<?php

declare(strict_types=1);

namespace App\Company\Event;

use App\Company\Enum\CompanyModule;

final readonly class CompanyModuleChanged
{
    public function __construct(public string $companyId, public CompanyModule $module, public bool $enabled)
    {
    }
}
