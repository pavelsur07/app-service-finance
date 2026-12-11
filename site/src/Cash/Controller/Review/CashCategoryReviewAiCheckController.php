<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\Service\AiCategorization\CashCategoryAiCheckGate;
use App\Cash\Message\RequestCashCategoryAiCheckMessage;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Перепроверить статьи месяца с ИИ (функция тарифа). Запрос собирает обработчик: примеры и история считаются долго.
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review/ai-check', name: 'cash_category_review_ai_check', methods: ['POST'])]
final class CashCategoryReviewAiCheckController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryAiCheckGate $gate,
        private readonly MessageBusInterface $bus,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(Request $request): RedirectResponse
    {
        $month = CashCategoryReviewMonth::fromKey($request->request->get('month'), $this->clock->now());
        $back = $this->redirectToRoute('cash_category_review_index', array_filter(['month' => $month?->key()]));
        if (!$this->isCsrfTokenValid('cash_category_review', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Неверный CSRF токен.');

            return $back;
        }
        $userId = $this->auditContextProvider->getActorUserId() ?? throw $this->createAccessDeniedException();
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $refusal = null === $month ? 'Форма устарела. Обновите страницу.' : $this->gate->refusal($companyId);
        if (null === $month || null !== $refusal) {
            $this->addFlash('danger', $refusal ?? '');

            return $back;
        }

        $this->bus->dispatch(new RequestCashCategoryAiCheckMessage($companyId, $month->key(), $userId));
        $this->addFlash('success', 'Запрос принят: ИИ проверит до 1000 самых крупных операций, которые ещё не проверял. Расхождения появятся в списке в течение часа.');

        return $back;
    }
}
