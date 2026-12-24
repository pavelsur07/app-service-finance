<?php

declare(strict_types=1);

namespace App\Company\Security;

use App\Company\Enum\CompanyModule;
use App\Company\Facade\CompanyModules;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class ActiveCompanyModules
{
    public function __construct(
        private ActiveCompanyService $active,
        private CompanyModules $modules,
        private RequestStack $requests,
    ) {
    }

    public function enabled(CompanyModule $module): bool
    {
        try {
            $id = (string) $this->active->getActiveCompany()->getId();
        } catch (NotFoundHttpException) {
            return false;
        }
        $attributes = $this->requests->getCurrentRequest()?->attributes;
        $key = '_disabled_modules_'.$id;
        if (!$attributes?->has($key)) {
            $attributes?->set($key, $this->modules->disabled($id));
        }

        return null !== $attributes && !\in_array($module->value, $attributes->get($key), true);
    }
}
