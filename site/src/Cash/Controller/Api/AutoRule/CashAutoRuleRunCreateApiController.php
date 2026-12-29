<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleRunRequest;
use App\Cash\Application\AutoRule\PreviewCashAutoRuleRunAction;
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

/** «Рассчитать»: сохраняет предпросмотр, операции не меняет. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rule-runs', name: 'api_cash_auto_rule_run_create', methods: ['POST'])]
final class CashAutoRuleRunCreateApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly PreviewCashAutoRuleRunAction $preview,
    ) {
    }

    #[OA\Post(summary: 'Рассчитать предпросмотр автоправил за период', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleRunRequest::class)))]
    #[OA\Response(response: 201, description: 'Предпросмотр сохранён', content: new OA\JsonContent(required: ['id'], properties: [new OA\Property(property: 'id', type: 'string', format: 'uuid')]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Неверная выборка (validation_failed) или счёт, правило не этой компании (domain_rule_violated)')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleRunRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $actorId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();

        return $this->json(['id' => ($this->preview)($company, $actorId, $request->filter())], 201);
    }
}
