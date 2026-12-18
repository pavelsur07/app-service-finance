<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\AutoRule;

use App\Cash\Api\Request\CashAutoRuleQualityRequest;
use App\Cash\Api\Response\AutoRule\CashAutoRuleQualityResponse;
use App\Cash\Enum\Transaction\CashAutoRuleQualityMetric;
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

/** Качество версии правила за период: счётчики показателей и операции выбранного показателя. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route(
    '/api/cash/auto-rules/{id}/quality/{revision}/{metric}',
    name: 'api_cash_auto_rule_quality',
    requirements: ['id' => '[0-9a-fA-F]{8}(?:-[0-9a-fA-F]{4}){3}-[0-9a-fA-F]{12}', 'revision' => '[1-9]\d*', 'metric' => 'assigned|corrected|conflicts|confirmed|unknown|matched'],
    methods: ['GET'],
)]
final class CashAutoRuleQualityApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashAutoRuleQualityPage $qualityPage,
    ) {
    }

    #[OA\Get(summary: 'Качество версии автоправила', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Показатели и операции', content: new OA\JsonContent(ref: new Model(type: CashAutoRuleQualityResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет такого правила у компании или версия больше текущей')]
    #[OA\Response(response: 422, description: 'Неверный период: {error: {code: invalid_filter, message}}')]
    public function __invoke(
        string $id,
        int $revision,
        CashAutoRuleQualityMetric $metric,
        #[MapQueryString(validationFailedStatusCode: 422)] CashAutoRuleQualityRequest $request = new CashAutoRuleQualityRequest(),
    ): JsonResponse {
        $view = $this->qualityPage->revision(
            (string) $this->companyService->getActiveCompany()->getId(),
            $id, $revision, $metric, (string) $request->from, (string) $request->to, $request->page(),
        );

        return $this->json(CashAutoRuleQualityResponse::fromView($view, $this->isGranted(ModuleAccess::FINANCE_WRITE))->toArray());
    }
}
