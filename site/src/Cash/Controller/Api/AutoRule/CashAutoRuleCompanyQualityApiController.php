<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleQualityRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleCompanyQualityResponse;
use App\Cash\Http\CashAutoRuleQualityPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Качество автоправил компании за период: покрытие по валюте и направлению, итоги расчётов. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/auto-rules/quality', name: 'api_cash_auto_rule_company_quality', methods: ['GET'])]
final class CashAutoRuleCompanyQualityApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleQualityPage $qualityPage,
    ) {
    }

    #[OA\Get(summary: 'Качество автоправил компании', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Покрытие и расчёты', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleCompanyQualityResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверный период: {error: {code: invalid_filter, message}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleQualityRequest $request = new CashAutoRuleQualityRequest(),
    ): JsonResponse {
        $view = $this->qualityPage->company((string) $this->companyService->getActiveCompany()->getId(), (string) $request->from, (string) $request->to);

        return $this->json(CashAutoRuleCompanyQualityResponse::fromView($view)->toArray());
    }
}
