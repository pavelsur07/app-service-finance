<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Response\CashflowCategoryFormOptions;
use App\Cash\Http\CashflowCategoryForm;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Варианты формы новой статьи. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/cashflow-categories/form', name: 'api_cash_cashflow_categories_form', methods: ['GET'])]
final class CashflowCategoryFormApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryForm $form,
    ) {
    }

    #[OA\Get(summary: 'Варианты формы статьи ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Родители и статьи ОПиУ', content: new OA\JsonContent(ref: new Model(type: CashflowCategoryFormOptions::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    public function __invoke(#[MapQueryParameter] string $parent = ''): JsonResponse
    {
        return $this->json($this->form->options($this->companyService->getActiveCompany(), requestedParent: $parent));
    }
}
