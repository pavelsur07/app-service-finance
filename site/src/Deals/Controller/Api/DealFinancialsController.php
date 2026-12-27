<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\FinancialsRequest;
use App\Deals\Infrastructure\Query\DealFinancials;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_READ)]
#[IsGranted(ModuleAccess::FINANCE_READ)]
final class DealFinancialsController extends AbstractController
{
    #[Route('/api/deals/financials', name: 'api_deal_financials', methods: ['GET'])]
    #[Route('/api/deals/{id}/financials', name: 'api_deal_financial_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    #[OA\Get(summary: 'Управленческие показатели сделок на дату', tags: ['Deals'])]
    #[OA\Response(response: 200, description: 'Финансовая сводка, суммы в рублях')]
    public function __invoke(ActiveCompanyService $active, DealFinancials $query, \App\Deals\Service\DealPlanning $planning, #[MapQueryString(validationFailedStatusCode: 422)] FinancialsRequest $request = new FinancialsRequest(), ?string $id = null): JsonResponse
    {
        $companyId = (string) $active->getActiveCompany()->getId();
        if (null === $id) {
            $showMembers = $this->isGranted(ModuleAccess::FINANCE_WRITE) && $this->isGranted(ModuleAccess::DEALS_WRITE);

            return $this->json($query->report($companyId, $request, showMembers: $showMembers));
        }
        $result = $query->card($companyId, $id, $request);
        if (null === $result['summary']) {
            throw $this->createNotFoundException();
        }

        if ($this->isGranted(ModuleAccess::FINANCE_WRITE) && $this->isGranted(ModuleAccess::DEALS_WRITE)) {
            $result['choices'] = $planning->choices($companyId, $result['summary']['counterparty_id']);
        }

        return $this->json($result);
    }
}
