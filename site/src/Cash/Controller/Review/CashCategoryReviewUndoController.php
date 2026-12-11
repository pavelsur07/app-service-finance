<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\Review\UndoCashCategoryReviewVerdictAction;
use App\Cash\Exception\CashCategoryReviewTransactionNotFoundException;
use App\Cash\Exception\CashTransactionMultiSplitException;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Отменить решение по операции проверки статей ДДС; операция и виденная версия — `seen[ID операции]`.
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review/undo', name: 'cash_category_review_undo', methods: ['POST'])]
final class CashCategoryReviewUndoController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly UndoCashCategoryReviewVerdictAction $action,
        private readonly ClockInterface $clock,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(Request $request): RedirectResponse
    {
        $month = CashCategoryReviewMonth::fromKey($request->query->get('month'), $this->clock->now());
        $seen = $request->request->all()['seen'] ?? null;
        $id = is_array($seen) && 1 === count($seen) ? (string) array_key_first($seen) : '';
        $version = is_array($seen) ? ($seen[$id] ?? null) : null;
        $back = $this->redirectToRoute('cash_category_review_index', CashCategoryReviewBackParams::of($request, $month, [$id]));
        if (!$this->isCsrfTokenValid('cash_category_review', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Неверный CSRF токен.');

            return $back;
        }
        if (null === $month || !Uuid::isValid($id) || !is_string($version)) {
            $this->addFlash('danger', 'Форма устарела. Обновите страницу.');

            return $back;
        }

        try {
            ($this->action)((string) $this->companyService->getActiveCompany()->getId(), $id, $version, $month);
        } catch (CashCategoryReviewTransactionNotFoundException) {
            throw $this->createNotFoundException();
        } catch (CashTransactionMultiSplitException|\DomainException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $back;
        }
        $this->addFlash('success', 'Решение отменено.');

        return $back;
    }
}
