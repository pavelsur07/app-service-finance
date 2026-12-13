<?php

declare(strict_types=1);

namespace App\Company\Facade;

use App\Company\Security\AccessLevel;

interface PartnerAccessFacadeInterface
{
    /** @phpstan-impure */
    public function level(string $userId, string $companyId, string $scopeId, bool $lock = false): AccessLevel;
}
