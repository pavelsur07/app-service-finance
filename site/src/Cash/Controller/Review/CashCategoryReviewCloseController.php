<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\Review\CloseCashCategoryReviewAction;
use App\Cash\Exception\CashCategoryReviewStateException;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review/close', name: 'cash_category_review_close', methods: ['POST'])]
final class CashCategoryReviewCloseController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CloseCashCategoryReviewAction $action,
        private readonly AuditContextProvider $auditContextProvider,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(Request $request): RedirectResponse
    {
        $back = $this->redirectToRoute('cash_category_review_index');
        if (!$this->isCsrfTokenValid('cash_category_review', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Неверный CSRF токен.');

            return $back;
        }
        $userId = $this->auditContextProvider->getActorUserId() ?? throw $this->createAccessDeniedException();
        $reviewId = (string) $request->request->get('reviewId', '');
        $periodFrom = PeriodField::parse($request->request->get('periodFrom'));
        $periodTo = PeriodField::parse($request->request->get('periodTo'));
        if (!Uuid::isValid($reviewId) || null === $periodFrom || null === $periodTo) {
            $this->addFlash('danger', 'Форма устарела. Обновите страницу.');

            return $back;
        }

        try {
            $review = ($this->action)((string) $this->companyService->getActiveCompany()->getId(), Uuid::fromString($reviewId)->toString(), $periodFrom, $periodTo, $userId);
        } catch (CashCategoryReviewStateException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $back;
        } catch (UniqueConstraintViolationException) {
            // Ключ формы занят чужой проверкой или период закрыт параллельно — как устаревшая форма.
            $this->addFlash('danger', 'Форма устарела. Обновите страницу.');

            return $back;
        }
        $this->addFlash('success', sprintf('Проверка закрыта: проверено %d, исправлено %d.', $review->getCheckedCount(), $review->getCorrectedCount()));

        return $back;
    }
}
