<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Review;

use App\Cash\Api\Request\CashCategoryReviewAiCheckRequest;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Http\CashCategoryReviewPage;
use App\Cash\Message\RequestCashCategoryAiCheckMessage;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Перепроверить статьи месяца с ИИ (функция тарифа). Запрос собирает обработчик: примеры и история считаются долго. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/category-review/ai-check', name: 'api_cash_category_review_ai_check', methods: ['POST'])]
final class CashCategoryReviewAiCheckApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewPage $page,
        private readonly CashCategoryAiCheckGate $gate,
        private readonly MessageBusInterface $bus,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Перепроверить статьи месяца с ИИ', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashCategoryReviewAiCheckRequest::class)))]
    #[OA\Response(response: 204, description: 'Запрос принят')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'validation_failed — поля запроса; domain_rule_violated — нет в тарифе, ИИ не подключён, лимит, прошлый запрос ещё идёт')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashCategoryReviewAiCheckRequest $request): Response
    {
        $userId = $this->audit->getActorUserId() ?? throw $this->createAccessDeniedException();
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $month = $this->page->month($request->month);
        $refusal = $this->gate->refusal($companyId);
        if (null !== $refusal) {
            throw new \DomainException($refusal);
        }
        $this->bus->dispatch(new RequestCashCategoryAiCheckMessage($companyId, $month->key(), $userId));

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
