<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Review;

use App\Cash\Api\Request\CashCategoryReviewVerdictRequest;
use App\Cash\Api\Response\CashCategoryReviewResponse;
use App\Cash\Application\Review\RecordCashCategoryReviewVerdictAction;
use App\Cash\Http\CashCategoryReviewPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Верно» или «Исправить» по операции или группе: всё или ничего. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/category-review/verdicts', name: 'api_cash_category_review_verdict', methods: ['POST'])]
final class CashCategoryReviewVerdictApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewPage $page,
        private readonly RecordCashCategoryReviewVerdictAction $record,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Решение по операциям проверки', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewVerdictRequest::class)))]
    #[OA\Response(response: 200, description: 'Новое состояние решённых операций и сводок', content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 404, description: 'cash_category_review_operation_not_found')]
    #[OA\Response(response: 422, description: 'validation_failed — поля запроса; domain_rule_violated — статья изменилась, месяц закрыт, статью выбрать нельзя')]
    public function __invoke(#[MapRequestPayload(serializationContext: CashCategoryReviewVerdictRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashCategoryReviewVerdictRequest $request): JsonResponse
    {
        $company = $this->companyService->getActiveCompany();
        $month = $this->page->month($request->month);
        $userId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
        $seen = $request->seen();
        ($this->record)((string) $company->getId(), $seen, $userId, null === $request->categoryId ? null : strtolower($request->categoryId), $month);

        return $this->json($this->page->operations($company, $month, array_keys($seen))->toArray());
    }
}
