<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\Review\SaveCashCategoryReviewMaterialityAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Ручной порог существенности; пустое поле — снова считать от оборота.
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review/materiality', name: 'cash_category_review_materiality', methods: ['POST'])]
final class CashCategoryReviewMaterialityController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly SaveCashCategoryReviewMaterialityAction $action,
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
        // «1 500 000,50» → «1500000.50».
        $raw = str_replace([' ', "\u{a0}", ','], ['', '', '.'], trim((string) $request->request->get('threshold', '')));
        if ('' !== $raw && (1 !== preg_match('/^\d{1,16}(\.\d{1,2})?$/', $raw) || 0 === bccomp($raw, '0', 2))) {
            $this->addFlash('danger', 'Порог — сумма в рублях больше нуля.');

            return $back;
        }

        ($this->action)((string) $this->companyService->getActiveCompany()->getId(), '' === $raw ? null : $raw, $userId);
        $this->addFlash('success', '' === $raw ? 'Порог считается от оборота.' : 'Порог существенности сохранён.');

        return $back;
    }
}
