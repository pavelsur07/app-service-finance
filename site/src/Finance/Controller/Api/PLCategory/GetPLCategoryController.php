<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryCard;
use App\Finance\Infrastructure\Http\PLCategoryForm;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/finance/pl-categories/{id}', name: 'api_finance_pl_categories_get', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
final class GetPLCategoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryRepository $categories,
        private readonly PLCategoryForm $form,
    ) {
    }

    #[OA\Get(summary: 'Карточка статьи ОПиУ', tags: ['Finance'])]
    #[OA\Response(response: 200, description: 'Поля статьи, использование и варианты формы', content: new OA\JsonContent(ref: new Model(type: PLCategoryCard::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Статья не найдена')]
    public function __invoke(string $id): JsonResponse
    {
        $company = $this->activeCompany->getActiveCompany();
        $category = $this->categories->findOneForCompany($id, (string) $company->getId()) ?? throw $this->createNotFoundException();

        return $this->json($this->form->card($company, $category));
    }
}
