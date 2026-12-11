<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\DTO\CashCategoryReviewGroup;
use App\Cash\Application\DTO\CashCategoryReviewMonth;
use App\Cash\Application\Review\RecordCashCategoryReviewVerdictAction;
use App\Cash\Enum\Review\CashCategoryReviewVerdict;
use App\Cash\Exception\CashCategoryReviewTransactionNotFoundException;
use App\Cash\Exception\CashTransactionMultiSplitException;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Верно» (без статьи в запросе) или «Исправить» (статья) по операции или группе операций проверки.
 * Операции и версии их статей, которые видел проверяющий, — `seen[ID операции]`.
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review/verdict', name: 'cash_category_review_verdict', methods: ['POST'])]
final class CashCategoryReviewVerdictController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly RecordCashCategoryReviewVerdictAction $action,
        private readonly AuditContextProvider $auditContextProvider,
        private readonly ClockInterface $clock,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_WRITE)]
    public function __invoke(Request $request): RedirectResponse
    {
        $month = CashCategoryReviewMonth::fromKey($request->query->get('month'), $this->clock->now());
        $seen = $request->request->all('seen');
        $back = $this->redirectToRoute('cash_category_review_index', array_filter([
            'month' => $month?->key(),
            'page' => $request->query->getInt('page'),
            '_fragment' => 1 === count($seen) ? 'tx-'.array_key_first($seen) : null,
        ]));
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
        $valid = array_filter($seen, static fn (mixed $version, int|string $id): bool => is_string($version) && Uuid::isValid((string) $id), \ARRAY_FILTER_USE_BOTH);
        if (null === $month || $valid !== $seen || [] === $seen || count($seen) > CashCategoryReviewGroup::MAX_OPERATIONS) {
            $this->addFlash('danger', 'Форма устарела. Обновите страницу.');

            return $back;
        }

        try {
            $verdicts = ($this->action)(
                (string) $this->companyService->getActiveCompany()->getId(),
                $seen,
                $userId,
                '' === $categoryId ? null : Uuid::fromString($categoryId)->toString(),
                $month,
            );
        } catch (CashCategoryReviewTransactionNotFoundException) {
            throw $this->createNotFoundException();
        } catch (CashTransactionMultiSplitException|\DomainException $e) {
            // Закрытый период, перевод, мультиразбивка, статья не найдена — как в форме правки.
            $this->addFlash('danger', $e->getMessage());

            return $back;
        }
        $done = in_array(CashCategoryReviewVerdict::CORRECTED, $verdicts, true) ? 'Статья исправлена' : 'Статья подтверждена';
        $this->addFlash('success', 1 === count($verdicts) ? $done.'.' : sprintf('%s у %d операций.', $done, count($verdicts)));

        return $back;
    }
}
