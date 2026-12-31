<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Response\CashflowGroupChartPlan;
use App\Cash\Application\Category\SyncCashflowGroupChartAction;
use App\Company\Facade\CompanyFacade;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Эталон группы»: план синхронизации активной компании и статьи без кода. Только чтение. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/cashflow-group-chart', name: 'api_cash_cashflow_group_chart', methods: ['GET'])]
final class CashflowGroupChartApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly SyncCashflowGroupChartAction $sync,
        private readonly CompanyFacade $companies,
    ) {
    }

    #[OA\Get(summary: 'План синхронизации статей ДДС с эталоном группы', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'План и статьи без кода', content: new OA\JsonContent(ref: new Model(type: CashflowGroupChartPlan::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        $plan = $this->sync->plan((string) $this->companyService->getActiveCompany()->getId());
        $head = null !== $plan->headCompanyId ? $this->companies->findById($plan->headCompanyId) : null;

        return $this->json(CashflowGroupChartPlan::fromPlan($plan, $head?->getName()));
    }
}
