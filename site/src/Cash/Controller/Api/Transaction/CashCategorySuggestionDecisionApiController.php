<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Application\AiCategorization\AcceptCashCategorySuggestionAction;
use App\Cash\Application\AiCategorization\DismissCashCategorySuggestionAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Решение по подсказке ИИ: «Принять» ставит статью (`accepted`, или `stale` — у операции уже статья),
 * «Отклонить» прячет подсказку. Уже решённая подсказка — 409, чужая — 404.
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
final class CashCategorySuggestionDecisionApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AuditContextProvider $audit,
        private readonly AcceptCashCategorySuggestionAction $accept,
        private readonly DismissCashCategorySuggestionAction $dismiss,
    ) {
    }

    #[OA\Post(summary: 'Принять подсказку статьи ИИ', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Решение', content: new OA\JsonContent(required: ['outcome'], properties: [new OA\Property(property: 'outcome', type: 'string', enum: ['accepted', 'stale'])]))]
    #[OA\Response(response: 404, description: 'Нет такой подсказки у компании')]
    #[OA\Response(response: 409, description: 'Подсказка уже обработана')]
    #[Route('/api/cash/ai-suggestions/{id}/accept', name: 'api_cash_category_suggestion_accept', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function accept(string $id): JsonResponse
    {
        $outcome = ($this->accept)($this->companyId(), $id, $this->actor());

        return $this->json(['outcome' => $outcome->value]);
    }

    #[OA\Post(summary: 'Отклонить подсказку статьи ИИ', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Отклонена')]
    #[OA\Response(response: 404, description: 'Нет такой подсказки у компании')]
    #[OA\Response(response: 409, description: 'Подсказка уже обработана')]
    #[Route('/api/cash/ai-suggestions/{id}/dismiss', name: 'api_cash_category_suggestion_dismiss', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
    public function dismiss(string $id): Response
    {
        ($this->dismiss)($this->companyId(), $id, $this->actor());

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    private function companyId(): string
    {
        return (string) $this->companyService->getActiveCompany()->getId();
    }

    private function actor(): string
    {
        return $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
    }
}
