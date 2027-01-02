<?php

declare(strict_types=1);

namespace App\Payroll\Controller;

use App\Company\Security\ModuleAccess;
use App\Payroll\Application\InvalidPayrollProject;
use App\Payroll\Application\PayrollAction;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[IsGranted(ModuleAccess::ADMIN_WRITE)]
#[Route('/payroll/change', name: 'payroll_change', methods: ['POST'])]
final class ChangePayrollController extends AbstractController
{
    public function __invoke(Request $request, ActiveCompanyService $active, AuditContextProvider $audit, PayrollAction $action): Response
    {
        $companyId = (string) $active->getActiveCompany()->getId();
        $actor = $audit->getActorUserId();
        if (null === $actor || !$this->isCsrfTokenValid('payroll_'.$companyId, $request->headers->get('X-CSRF-Token'))) {
            throw $this->createAccessDeniedException();
        }
        $body = $request->toArray();
        $version = $body['version'] ?? null;
        $intent = $body['intent'] ?? null;
        if (!is_int($version) || $version < 0 || !is_string($intent)) {
            throw new \DomainException('Обновите страницу и повторите действие.');
        }
        try {
            if ('employee' === $intent && is_array($body['employee'] ?? null)) {
                $action->employee($companyId, $body['employee'], $version);
            } else {
                $lines = $body['lines'] ?? [];
                if (!is_string($body['month'] ?? null) || !is_array($lines) || !array_is_list($lines) || count(array_filter($lines, 'is_array')) !== count($lines) || ('save' === $intent && !isset($body['lines']))) {
                    throw new \DomainException('Проверьте строки ведомости.');
                }
                $action->change($companyId, $actor, $body['month'], $version, $intent, $lines, is_string($body['reviewed'] ?? null) ? $body['reviewed'] : null);
            }
        } catch (InvalidPayrollProject $error) {
            $key = $error->employeeId.'.'.$error->field.'.'.$error->projectId;

            return $this->json(['error' => ['code' => 'validation_failed', 'message' => $error->getMessage(), 'fields' => [$key => $error->getMessage()]]], 422);
        }

        return new Response(null, 204);
    }
}
