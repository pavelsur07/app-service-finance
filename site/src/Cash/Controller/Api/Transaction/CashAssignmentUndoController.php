<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Response\CashAssignmentBatchResponse;
use App\Cash\Application\Transaction\UndoCashAssignmentAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/assignment-batches/{id}/undo', name: 'api_cash_assignment_batch_undo', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashAssignmentUndoController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly UndoCashAssignmentAction $action,
    ) {
    }

    #[OA\Post(summary: 'Отменить последнее назначение целиком', tags: ['Cash'])]
    #[OA\Response(response: 409, description: 'Отменить нельзя: `fields` — ID операции и причина')]
    #[OA\Response(response: 200, description: 'Отменить последнее назначение целиком', content: new OA\JsonContent(ref: new Model(type: CashAssignmentBatchResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа')]
    public function __invoke(string $id): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();

        return $this->json(($this->action)($company, $actorId, $id));
    }
}
