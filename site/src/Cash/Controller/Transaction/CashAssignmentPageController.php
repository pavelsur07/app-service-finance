<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Entity\Transaction\CashflowCategory;
use App\Cash\Enum\Transaction\CashflowCategoryStatus;
use App\Cash\Infrastructure\Http\CashApiCsrfListener;
use App\Cash\Infrastructure\Query\CashAssignmentBatchStore;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Разнести операции» — shell React-острова `cash-assignment`; данные остров берёт из /api/cash/assignment-*. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/finance/cash-transactions/assign', name: 'cash_transaction_assign', methods: ['GET'], priority: 1)]
final class CashAssignmentPageController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly MoneyAccountRepository $accounts,
        private readonly CashflowCategoryRepository $categories,
        private readonly CashAssignmentBatchStore $batches,
        private readonly AuditContextProvider $audit,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    public function __invoke(): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        // Назначить можно только действующую конечную статью, кроме «Нераспределено».
        $categories = array_filter($this->categories->findTreeByCompany($company), static fn (CashflowCategory $category): bool => CashflowCategoryStatus::ACTIVE === $category->getStatus()
            && !\in_array($category->getSystemCode(), [CashflowCategory::CODE_UNALLOCATED, CashflowCategory::SYSTEM_UNALLOCATED], true));

        return $this->render('transaction/assign.html.twig', ['props' => [
            'companyId' => $companyId,
            'csrfToken' => $this->csrf->getToken(CashApiCsrfListener::TOKEN_ID)->getValue(),
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'accounts' => array_map(
                static fn ($account): array => ['id' => (string) $account->getId(), 'name' => $account->getName()],
                $this->accounts->findBy(['company' => $company]),
            ),
            'categories' => CashflowCategoryTreeBuilder::flat($categories),
            'recentCategoryIds' => $this->batches->recentCategoryIds($companyId, (string) $this->audit->getActorUserId()),
        ]]);
    }
}
