<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryList;
use App\Finance\Infrastructure\Query\PLCategoryListQuery;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories', name: 'api_finance_pl_categories', methods: ['GET'])]
final class GetPLCategoryListController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryListQuery $list,
    ) {
    }

    #[OA\Get(summary: 'Категории ОПиУ активной компании', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Дерево статей в порядке обхода', content: new OA\JsonContent(ref: new Model(type: PLCategoryList::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        return $this->json(($this->list)($this->activeCompany->getActiveCompany()));
    }
}
