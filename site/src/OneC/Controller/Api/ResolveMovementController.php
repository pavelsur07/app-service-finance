<?php

declare(strict_types=1);

namespace App\OneC\Controller\Api;

use App\Company\Entity\User;
use App\Company\Security\ModuleAccess;
use App\OneC\Application\ResolveMovementAction;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/onec/connections/{id}/movements/{org}/{guid}/{package}/{decision}', name: 'api_onec_resolve_movement', requirements: [
    'id' => Requirement::UUID, 'org' => InvoiceCardController::GUID, 'guid' => InvoiceCardController::GUID,
    'package' => InvoiceCardController::GUID, 'decision' => 'apply|keep|cancel|undo',
], methods: ['POST'])]
final class ResolveMovementController extends AbstractController
{
    #[OA\Post(summary: 'Разрешить расхождение выписки', tags: ['OneC'])]
    #[OA\Response(response: 204, description: 'Решение принято')]
    #[OA\Response(response: 409, description: 'Расхождение изменилось или недоступно')]
    public function __invoke(string $id, string $org, string $guid, string $package, string $decision, \Symfony\Component\HttpFoundation\Request $request, #[CurrentUser] User $user, ActiveCompanyService $activeCompany, ResolveMovementAction $resolve): JsonResponse
    {
        $company = $activeCompany->getActiveCompany();
        if (\in_array($decision, ['cancel', 'undo'], true)) {
            $this->denyAccessUnlessGranted(ModuleAccess::ADMIN_WRITE);
        }
        try {
            $resolve((string) $company->getId(), $id, $org, strtolower($guid), $package, $decision, (string) $user->getId(), $request->getPayload()->getString('current_version'));
        } catch (\DomainException $e) {
            return $this->json(['error' => ['code' => 'decision_rejected', 'message' => $e->getMessage()]], 409);
        }

        return new JsonResponse(status: 204);
    }
}
