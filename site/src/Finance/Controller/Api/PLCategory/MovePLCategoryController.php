<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Request\MovePLCategoryRequest;
use App\Finance\Application\MovePLCategoryAction;
use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/{id}/move', name: 'api_finance_pl_categories_move', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class MovePLCategoryController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryRepository $categories,
        private readonly MovePLCategoryAction $move,
    ) {
    }

    #[OA\Post(summary: 'Поднять или опустить статью ОПиУ среди соседних', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: MovePLCategoryRequest::class)))]
    #[OA\Response(response: 204, description: 'Порядок изменён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 404, description: 'Статья не найдена')]
    #[OA\Response(response: 422, description: 'Статья уже крайняя или неверное направление')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] MovePLCategoryRequest $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $category = $this->categories->findOneForCompany($id, $companyId) ?? throw $this->createNotFoundException();
        ($this->move)($category, $companyId, $request->direction);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
