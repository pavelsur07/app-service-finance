<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Application\Category\ApplyCashflowGroupChartAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Применение плана синхронизации с эталоном группы. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-group-chart/apply', name: 'api_cash_cashflow_group_chart_apply', methods: ['POST'])]
final class CashflowGroupChartApplyApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ApplyCashflowGroupChartAction $apply,
    ) {
    }

    #[OA\Post(summary: 'Применить план синхронизации с эталоном группы', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Что сделано', content: new OA\JsonContent(required: ['bound', 'created', 'conflicts'], properties: [
        new OA\Property(property: 'bound', type: 'integer'),
        new OA\Property(property: 'created', type: 'integer'),
        new OA\Property(property: 'conflicts', type: 'integer'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    public function __invoke(): JsonResponse
    {
        $result = ($this->apply)((string) $this->companyService->getActiveCompany()->getId());

        return $this->json(['bound' => \count($result->bind), 'created' => \count($result->create), 'conflicts' => \count($result->conflicts)]);
    }
}
