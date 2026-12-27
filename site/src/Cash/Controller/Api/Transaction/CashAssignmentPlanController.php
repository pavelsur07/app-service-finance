<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashAssignmentPlanRequest;
use App\Cash\Api\Response\CashAssignmentPlanResponse;
use App\Cash\Application\Transaction\PrepareCashAssignmentAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/assignment-batches', name: 'api_cash_assignment_batch_prepare', methods: ['POST'])]
final class CashAssignmentPlanController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly PrepareCashAssignmentAction $action,
    ) {
    }

    #[OA\Post(summary: 'Подготовить назначение статьи', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAssignmentPlanRequest::class)))]
    #[OA\Response(response: 422, description: 'Неверный состав или статья')]
    #[OA\Response(response: 200, description: 'Подготовить назначение статьи', content: new OA\JsonContent(ref: new Model(type: CashAssignmentPlanResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashAssignmentPlanRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();

        return $this->json(($this->action)($company, $actorId, $request->category_id, $request->ids));
    }
}
