<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Review;

use App\Cash\Api\Request\CashCategoryReviewQueryRequest;
use App\Cash\Api\Response\CashCategoryReviewResponse;
use App\Cash\Http\CashCategoryReviewPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Проверка статей месяца. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/category-review', name: 'api_cash_category_review_show', methods: ['GET'])]
final class CashCategoryReviewShowApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewPage $page,
    ) {
    }

    #[OA\Get(summary: 'Проверка статей ДДС за месяц', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'По 50 строк; operation — только эта операция', content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'validation_failed — параметры адреса')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashCategoryReviewQueryRequest $request = new CashCategoryReviewQueryRequest()): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $month = $this->page->monthOrLast($request->month);
        $response = null === $request->operation
            ? $this->page->page($company, $month, $request->page, CashCategoryReviewQueryRequest::SHOW_ALL === $request->show)
            : $this->page->operations($company, $month, [strtolower($request->operation)]);

        return $this->json($response->toArray());
    }
}
