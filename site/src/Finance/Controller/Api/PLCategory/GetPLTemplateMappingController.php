<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLTemplateMappingView;
use App\Finance\Application\Service\PLTemplateMappingBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories/import/template-mapping', name: 'api_finance_pl_categories_template_mapping', methods: ['GET'])]
final class GetPLTemplateMappingController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLTemplateMappingBuilder $builder,
    ) {
    }

    #[OA\Get(summary: 'Статьи шаблона, которых нет у компании, и подходящие им свои статьи', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Строки сопоставления', content: new OA\JsonContent(ref: new Model(type: PLTemplateMappingView::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();

        return $this->json(PLTemplateMappingView::fromMapping($company->getBusinessProfile()->label(), $this->builder->build($company)));
    }
}
