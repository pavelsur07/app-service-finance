<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Response\CashAssignmentBatchResponse;
use App\Cash\Infrastructure\Query\CashAssignmentBatchQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/assignment-batches/last', name: 'api_cash_assignment_batch_last', methods: ['GET'])]
final class CashAssignmentLastController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly CashAssignmentBatchQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Последнее назначение пользователя', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Последнее назначение пользователя', content: new OA\JsonContent(required: ['batch'], properties: [new OA\Property(property: 'batch', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: CashAssignmentBatchResponse::class))])]))]
    #[OA\Response(response: 403, description: 'Нет доступа')]
    public function __invoke(): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();

        return $this->json(['batch' => $this->query->last((string) $company->getId(), $actorId)]);
    }
}
