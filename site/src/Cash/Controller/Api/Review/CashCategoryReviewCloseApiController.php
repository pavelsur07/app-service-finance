<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Review;

use App\Cash\Api\Request\CashCategoryReviewCloseRequest;
use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Cash\Http\CashCategoryReviewPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Закрытие проверки месяца; повтор с тем же review_id возвращает ту же проверку. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/category-review/close', name: 'api_cash_category_review_close', methods: ['POST'])]
final class CashCategoryReviewCloseApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewPage $page,
        private readonly CloseCashCategoryReviewAction $close,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Закрыть проверку месяца', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewCloseRequest::class)))]
    #[OA\Response(response: 200, description: 'Закрыта', content: new OA\JsonContent(required: ['checked', 'corrected'], properties: [
        new OA\Property(property: 'checked', type: 'integer'),
        new OA\Property(property: 'corrected', type: 'integer'),
    ]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'validation_failed — поля запроса; domain_rule_violated — есть нерешённые операции, месяц уже закрыт, ИИ ещё отвечает')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashCategoryReviewCloseRequest $request): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $userId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
        try {
            $review = ($this->close)($companyId, strtolower($request->reviewId), $this->page->month($request->month), $userId);
        } catch (UniqueConstraintViolationException) {
            // Ключ занят чужой проверкой или период закрыт параллельно.
            throw CashCategoryReviewStateException::stale();
        }

        return $this->json(['checked' => $review->getCheckedCount(), 'corrected' => $review->getCorrectedCount()]);
    }
}
