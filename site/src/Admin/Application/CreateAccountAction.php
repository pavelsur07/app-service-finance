<?php

declare(strict_types=1);

namespace App\Admin\Application;

use App\Company\Entity\Company;
use App\Company\Entity\User;
use App\Company\Enum\BusinessProfile;
use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyFacade;

final readonly class CreateAccountAction
{
    public function __construct(
        private CompanyFacade $companyFacade,
    ) {
    }

    /** @param list<string>|null $enabled */
    public function __invoke(User $account, string $plainPassword, string $companyName, BusinessProfile $businessProfile = BusinessProfile::DEFAULT, ?array $enabled = null, ?string $actorId = null): Company
    {
        $disabled = null === $enabled ? [] : array_values(array_diff(CompanyModule::choices(), $enabled));

        return $this->companyFacade->createOwnerAccount((string) $account->getEmail(), $plainPassword, $companyName, $businessProfile, $disabled, $actorId);
    }
}
