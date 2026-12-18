<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleCandidatesRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleCandidatesResponse;
use App\Cash\Http\CashRuleCandidatesPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Кандидаты автоправил: строгие, проверенные на периоде, поиски фраз с ИИ и их проверка, предложения ИИ. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/auto-rules/candidates', name: 'api_cash_auto_rule_candidates', methods: ['GET'])]
final class CashAutoRuleCandidatesApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashRuleCandidatesPage $candidatesPage,
    ) {
    }

    #[OA\Get(summary: 'Кандидаты автоправил ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Кандидаты', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleCandidatesResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Поиск фразы (search) или правило (rule) не найдены у компании')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleCandidatesRequest $request = new CashAutoRuleCandidatesRequest(),
    ): JsonResponse {
        $view = $this->candidatesPage->build((string) $this->companyService->getActiveCompany()->getId(), (string) $request->search, (string) $request->rule);

        return $this->json(CashAutoRuleCandidatesResponse::fromView($view, $this->isGranted(ModuleAccess::FINANCE_WRITE))->toArray());
    }
}
