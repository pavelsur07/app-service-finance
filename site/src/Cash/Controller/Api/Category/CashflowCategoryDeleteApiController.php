<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Application\Category\DeleteCashflowCategoryAction;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories/{id}', name: 'api_cash_cashflow_categories_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class CashflowCategoryDeleteApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
        private readonly DeleteCashflowCategoryAction $delete,
    ) {
    }

    #[OA\Delete(summary: 'Удалить статью ДДС', tags: ['Cash'])]
    #[OA\Response(response: 204, description: 'Статья удалена')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой статьи у компании')]
    #[OA\Response(response: 422, description: 'Статья системная, базового дерева, с вложенными или используется')]
    public function __invoke(string $id): Response
    {
        $category = $this->categories->findOneByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId()) ?? throw $this->createNotFoundException();
        ($this->delete)($category);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
