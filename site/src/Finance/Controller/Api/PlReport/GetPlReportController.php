<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PlReport;

use App\Company\Security\ModuleAccess;
use App\Finance\Infrastructure\Http\PlReportPreviewParamsResolver;
use App\Finance\Report\PlReportDrilldown;
use App\Finance\Report\PlReportPreviewBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Отчёт ОПиУ для React-острова страницы `/finance/report/preview`: параметры — как в её адресе
 * (PlReportPreviewParamsResolver), поэтому остров передаёт строку запроса без разбора.
 */
#[OA\Tag(name: 'Finance')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-report', name: 'api_finance_pl_report', methods: ['GET'])]
final class GetPlReportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PlReportPreviewParamsResolver $paramsResolver,
        private readonly PlReportPreviewBuilder $reports,
        private readonly PlReportDrilldown $drilldown,
    ) {
    }

    #[OA\Get(summary: 'Отчёт о прибылях и убытках активной компании', tags: ['Finance'])]
    #[OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Parameter(name: 'grouping', in: 'query', schema: new OA\Schema(type: 'string', enum: ['day', 'week', 'month', 'quarter']))]
    #[OA\Parameter(name: 'layout', in: 'query', schema: new OA\Schema(type: 'string', enum: ['periods', 'projects']))]
    #[OA\Parameter(name: 'company', description: 'Компания, для которой открыта страница; пусто — не сверять', in: 'query', schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(response: 200, description: 'Отчёт', content: new OA\JsonContent(ref: new Model(type: PlReportResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась после открытия страницы: {error: {code: company_changed, message}}')]
    public function __invoke(Request $request): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $companyId = (string) $company->getId();
        if (!\in_array($request->query->get('company', ''), ['', $companyId], true)) {
            return $this->json(
                ['error' => ['code' => 'company_changed', 'message' => 'Активная компания изменилась. Обновите страницу.']],
                Response::HTTP_CONFLICT,
            );
        }
        $params = $this->paramsResolver->resolve($companyId, $request->query);

        $report = $this->reports->build($company, $params);

        return $this->json((new PlReportResponse(
            $params,
            $report,
            $this->drilldown->rows($company),
            $this->drilldown->columns($params, $report),
        ))->toArray());
    }
}
