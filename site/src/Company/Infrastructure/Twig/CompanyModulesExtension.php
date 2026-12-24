<?php

declare(strict_types=1);

namespace App\Company\Infrastructure\Twig;

use App\Company\Enum\CompanyModule;
use App\Company\Security\ActiveCompanyModules;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class CompanyModulesExtension extends AbstractExtension
{
    public function __construct(private readonly ActiveCompanyModules $modules)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('company_module_enabled', fn (string $code): bool => $this->modules->enabled(CompanyModule::from($code)))];
    }
}
