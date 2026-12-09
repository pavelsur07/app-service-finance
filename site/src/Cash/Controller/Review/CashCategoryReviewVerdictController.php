<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\Review\RecordCashCategoryReviewVerdictAction;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Exception\CashCategoryReviewTransactionNotFoundException;
use App\Cash\Exception\CashTransactionMultiSplitException;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Верно» (без статьи в запросе) или «Исправить» (статья) по операции проверки.
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review/{transactionId}/verdict', name: 'cash_category_review_verdict', requirements: ['transactionId' => Requirement::UUID], methods: ['POST'])]
final class CashCategoryReviewVerdictController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly RecordCashCategoryReviewVerdictAction $action,
        private readonly AuditContextProvider $auditContextProvider,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(string $transactionId, Request $request): RedirectResponse
    {
        $back = $this->redirect($this->generateUrl('cash_category_review_index').'#tx-'.$transactionId);
        if (!$this->isCsrfTokenValid('cash_category_review', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Неверный CSRF токен.');

            return $back;
        }
        $userId = $this->auditContextProvider->getActorUserId() ?? throw $this->createAccessDeniedException();
        $categoryId = trim((string) $request->request->get('categoryId', ''));
        if ('' !== $categoryId && !Uuid::isValid($categoryId)) {
            $this->addFlash('danger', 'Выберите статью из списка.');

            return $back;
        }
        $periodTo = PeriodField::parse($request->request->get('periodTo'));
        $seen = $request->request->get('seenVersion');
        if (null === $periodTo || !is_string($seen)) {
            $this->addFlash('danger', 'Форма устарела. Обновите страницу.');

            return $back;
        }

        try {
            $verdict = ($this->action)(
                (string) $this->companyService->getActiveCompany()->getId(),
                $transactionId,
                $userId,
                '' === $categoryId ? null : Uuid::fromString($categoryId)->toString(),
                $periodTo,
                $seen,
            );
        } catch (CashCategoryReviewTransactionNotFoundException) {
            throw $this->createNotFoundException();
        } catch (CashTransactionMultiSplitException|\DomainException $e) {
            // Закрытый период, перевод, мультиразбивка, статья не найдена — как в форме правки.
            $this->addFlash('danger', $e->getMessage());

            return $back;
        }
        $this->addFlash('success', CashCategoryReviewVerdict::CORRECTED === $verdict ? 'Статья исправлена.' : 'Статья подтверждена.');

        return $back;
    }
}
