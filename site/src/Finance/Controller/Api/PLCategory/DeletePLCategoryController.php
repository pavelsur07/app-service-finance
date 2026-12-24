<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Application\DeletePLCategoryAction;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/{id}', name: 'api_finance_pl_categories_delete', requirements: ['id' => Requirement::UUID], methods: ['DELETE'])]
final class DeletePLCategoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryRepository $categories,
        private readonly DeletePLCategoryAction $delete,
    ) {
    }

    #[OA\Delete(summary: 'Удалить статью ОПиУ', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Статья удалена')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Статья не найдена')]
    #[OA\Response(response: 422, description: 'Статья используется')]
    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $category = $this->categories->findOneForCompany($id, $companyId) ?? throw $this->createNotFoundException();
        ($this->delete)($category, $companyId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
