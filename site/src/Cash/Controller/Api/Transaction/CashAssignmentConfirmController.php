<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashAssignmentConfirmRequest;
use App\Cash\Api\Response\CashAssignmentBatchResponse;
use App\Cash\Application\Transaction\ConfirmCashAssignmentAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/assignment-batches/{id}/confirm', name: 'api_cash_assignment_batch_confirm', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashAssignmentConfirmController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly ConfirmCashAssignmentAction $action,
    ) {
    }

    #[OA\Post(summary: 'Применить подготовленное назначение целиком', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAssignmentConfirmRequest::class)))]
    #[OA\Response(response: 409, description: 'План устарел: `fields` — ID операции и причина')]
    #[OA\Response(response: 200, description: 'Применить подготовленное назначение целиком', content: new OA\JsonContent(ref: new Model(type: CashAssignmentBatchResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] CashAssignmentConfirmRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();

        return $this->json(($this->action)($company, $actorId, $id, $request->key, $request->ids));
    }
}
