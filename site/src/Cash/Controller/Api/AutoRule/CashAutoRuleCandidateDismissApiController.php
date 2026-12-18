<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleCandidateDismissRequest;
use App\Cash\Application\AutoRule\DismissCashRuleCandidateAction;
use App\Cash\Exception\CashAutoRuleNotFoundException;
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

/** Отклонить кандидата правила; повтор по отклонённому — тот же ответ. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/auto-rules/candidates/dismiss', name: 'api_cash_auto_rule_candidate_dismiss', methods: ['POST'])]
final class CashAutoRuleCandidateDismissApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly DismissCashRuleCandidateAction $dismiss,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Отклонить кандидата автоправила', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashAutoRuleCandidateDismissRequest::class)))]
    #[OA\Response(response: 200, description: 'Отклонён', content: new OA\JsonContent(required: ['message'], properties: [
        new OA\Property(property: 'message', type: 'string', example: 'Кандидат отклонён.'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Ключ не 64 hex или кандидата нет')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashAutoRuleCandidateDismissRequest $request): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        if (!($this->dismiss)($companyId, $request->key, (string) $request->search, (string) $this->audit->getActorUserId())) {
            throw new CashAutoRuleNotFoundException();
        }

        return $this->json(['message' => 'Кандидат отклонён.']);
    }
}
