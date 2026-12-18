<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleQualityRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleCoverageOperationsResponse;
use App\Cash\Application\DTO\CashAutoRuleQualityPeriod;
use App\Cash\Enum\Transaction\CashAutoRuleCoverageMetric;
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

/** Операции строки отчёта о покрытии (ссылки отчёта качества компании), 50 на страницу. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route(
    '/api/cash/auto-rules/quality/operations/{metric}',
    name: 'api_cash_auto_rule_coverage_operations',
    requirements: ['metric' => 'eligible|covered|unattributed|observed|no_match|category_conflict'],
    methods: ['GET'],
)]
final class CashAutoRuleCoverageOperationsApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleQualityPage $qualityPage,
    ) {
    }

    #[OA\Get(summary: 'Операции отчёта о покрытии автоправилами', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Операции', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleCoverageOperationsResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверный период, валюта или направление: {error: {code: invalid_filter, message}}')]
    public function __invoke(
        CashAutoRuleCoverageMetric $metric,
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleQualityRequest $request = new CashAutoRuleQualityRequest(),
    ): JsonResponse {
        $period = CashAutoRuleQualityPeriod::fromStrings((string) $request->from, (string) $request->to);
        $currency = (string) $request->currency;
        $direction = (string) $request->direction;
        $pager = $this->qualityPage->coverageOperations((string) $this->companyService->getActiveCompany()->getId(), $metric, $period, $currency, $direction, $request->page());

        return $this->json(CashAutoRuleCoverageOperationsResponse::from($metric, $period, $currency, $direction, $pager)->toArray());
    }
}
