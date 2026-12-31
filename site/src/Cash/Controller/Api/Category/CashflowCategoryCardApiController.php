<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Response\CashflowCategoryCard;
use App\Cash\Http\CashflowCategoryForm;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Карточка статьи с вариантами формы. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/cashflow-categories/{id}', name: 'api_cash_cashflow_categories_card', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class CashflowCategoryCardApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
        private readonly CashflowCategoryForm $form,
    ) {
    }

    #[OA\Get(summary: 'Карточка статьи ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Статья и варианты формы', content: new OA\JsonContent(ref: new Model(type: CashflowCategoryCard::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Нет такой статьи у компании')]
    public function __invoke(string $id): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $category = $this->categories->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();

        return $this->json($this->form->card($company, $category));
    }
}
