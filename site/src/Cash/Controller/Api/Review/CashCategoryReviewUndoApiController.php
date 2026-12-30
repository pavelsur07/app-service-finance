<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Review;

use App\Cash\Api\Request\CashCategoryReviewUndoRequest;
use App\Cash\Api\Response\CashCategoryReviewResponse;
use App\Cash\Application\Review\UndoCashCategoryReviewVerdictAction;
use App\Cash\Http\CashCategoryReviewPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Отмена решения по операции незакрытого месяца. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/category-review/undo', name: 'api_cash_category_review_undo', methods: ['POST'])]
final class CashCategoryReviewUndoApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewPage $page,
        private readonly UndoCashCategoryReviewVerdictAction $undo,
    ) {
    }

    #[OA\Post(summary: 'Отменить решение по операции', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewUndoRequest::class)))]
    #[OA\Response(response: 200, description: 'Новое состояние операции и сводок', content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'cash_category_review_operation_not_found')]
    #[OA\Response(response: 422, description: 'validation_failed — поля запроса; domain_rule_violated — решение изменилось, месяц закрыт')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashCategoryReviewUndoRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $month = $this->page->month($request->month);
        $id = strtolower($request->id);
        ($this->undo)((string) $company->getId(), $id, $request->version, $month);

        return $this->json($this->page->operations($company, $month, [$id])->toArray());
    }
}
