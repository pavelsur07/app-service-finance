<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Request\MoveCashflowCategoryRequest;
use App\Cash\Application\Category\MoveCashflowCategoryAction;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories/{id}/move', name: 'api_cash_cashflow_categories_move', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class CashflowCategoryMoveApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
        private readonly MoveCashflowCategoryAction $move,
    ) {
    }

    #[OA\Post(summary: 'Поднять или опустить статью ДДС среди соседних', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: MoveCashflowCategoryRequest::class)))]
    #[OA\Response(response: 204, description: 'Порядок изменён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'Нет такой статьи у компании')]
    #[OA\Response(response: 422, description: 'Статья системная, крайняя, рядом системная или неверное направление')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] MoveCashflowCategoryRequest $request): Response
    {
        $category = $this->categories->findOneByIdAndCompanyId($id, (string) $this->companyService->getActiveCompany()->getId()) ?? throw $this->createNotFoundException();
        ($this->move)($category, $request->direction);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
