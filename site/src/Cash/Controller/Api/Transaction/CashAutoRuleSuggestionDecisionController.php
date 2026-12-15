<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashAutoRuleSuggestionDecisionRequest;
use App\Cash\Application\AutoRule\DecideCashAutoRuleSuggestionAction;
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

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CashAutoRuleSuggestionDecisionController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly DecideCashAutoRuleSuggestionAction $decide,
    ) {
    }

    #[OA\Post(summary: 'Принять или отклонить предложение автоправила', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleSuggestionDecisionRequest::class)))]
    #[OA\Response(response: 200, description: 'Результат решения', content: new OA\JsonContent(required: ['outcome'], properties: [
        new OA\Property(property: 'outcome', type: 'string', enum: ['accepted', 'dismissed', 'stale']),
        new OA\Property(property: 'message', type: 'string', nullable: true),
    ]))]
    #[Route('/api/cash/transactions/{id}/auto-rule/suggestions/{ruleId}', name: 'api_cash_auto_rule_suggestion_decide', requirements: ['id' => Requirement::UUID, 'ruleId' => Requirement::UUID], methods: ['POST'])]
    public function __invoke(string $id, string $ruleId, #[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleSuggestionDecisionRequest $request): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
        $result = ($this->decide)($companyId, $id, $ruleId, $request->revision, $actorId, $request->confirmation, $request->accept);

        return $this->json(['outcome' => $result->outcome->value, 'message' => $result->message]);
    }
}
