<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Response\CashflowCategoryList;
use App\Cash\Infrastructure\Query\CashflowCategoryListQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/cashflow-categories', name: 'api_cash_cashflow_categories', methods: ['GET'])]
final class CashflowCategoryListApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryListQuery $list,
    ) {
    }

    #[OA\Get(summary: 'Статьи ДДС активной компании', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Дерево статей в порядке обхода', content: new OA\JsonContent(ref: new Model(type: CashflowCategoryList::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        return $this->json(($this->list)($this->companyService->getActiveCompany()));
    }
}
