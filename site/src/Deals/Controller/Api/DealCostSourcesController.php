<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Deals\Exception\ValidationFailed;
use App\Deals\Repository\DealRepository;
use App\Deals\Service\DealCosts;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_WRITE)]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/deals/{id}/cost-sources', name: 'api_deal_cost_sources', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class DealCostSourcesController extends AbstractController
{
    #[OA\Get(summary: 'Расходы ОПиУ для распределения по сделкам', tags: ['Deals'])]
    #[OA\Response(response: 200, description: 'Строки фактических расходов с доступным остатком')]
    public function __invoke(string $id, ActiveCompanyService $active, DealRepository $deals, DealCosts $costs, #[MapQueryParameter] string $q = '', #[MapQueryParameter] int $page = 1): JsonResponse
    {
        $company = $active->getActiveCompany();
        if (null === $deals->findOneByIdForCompany(Uuid::fromString($id), $company)) {
            throw $this->createNotFoundException();
        }
        if ($page < 1 || $page > 1000000 || mb_strlen($q) > 120) {
            throw new ValidationFailed('Проверьте страницу и строку поиска.');
        }

        return $this->json($costs->sources((string) $company->getId(), $q, $page));
    }
}
