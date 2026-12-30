<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Review;

use App\Cash\Api\Request\CashCategoryReviewMaterialityRequest;
use App\Cash\Application\Review\SaveCashCategoryReviewMaterialityAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ручной порог существенности; null — снова считать от оборота. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/category-review/materiality', name: 'api_cash_category_review_materiality', methods: ['PUT'])]
final class CashCategoryReviewMaterialityApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly SaveCashCategoryReviewMaterialityAction $save,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Put(summary: 'Порог существенности проверки', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewMaterialityRequest::class)))]
    #[OA\Response(response: 204, description: 'Сохранён')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'validation_failed — fields.threshold')]
    public function __invoke(#[MapRequestPayload(serializationContext: CashCategoryReviewMaterialityRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] CashCategoryReviewMaterialityRequest $request): Response
    {
        $userId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
        ($this->save)((string) $this->companyService->getActiveCompany()->getId(), $request->threshold, $userId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
