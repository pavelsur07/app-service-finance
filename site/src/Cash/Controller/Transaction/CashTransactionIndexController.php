<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Application\DTO\CashTransactionFilters;
use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Enum\FiatCurrency;
use App\Cash\Infrastructure\Http\CashApiCsrfListener;
use App\Cash\Infrastructure\Query\CashCategoryReviewQuery;
use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Company\Facade\CompanyFacade;
use App\Company\Facade\CounterpartyFacade;
use App\Company\Facade\DTO\CounterpartyChoiceDTO;
use App\Company\Facade\FinancialResponsibilityCenterFacade;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Операции ДДС» — shell React-острова `cash-transactions` (assets/react/modules/cash/features/transactions-list):
 * список, фильтры и действия остров берёт из /api/cash/*, страница отдаёт справочники и токен.
 */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionIndexController extends AbstractController
{
    private const COUNTERPARTIES_BEFORE_SEARCH = 20;

    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly MoneyAccountRepository $accountRepo,
        private readonly CashflowCategoryRepository $categoryRepo,
        private readonly CounterpartyFacade $counterpartyFacade,
        private readonly CashCategoryReviewQuery $reviewQuery,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly ClockInterface $clock,
        private readonly CompanyFacade $companies,
        private readonly FinancialResponsibilityCenterFacade $centers,
    ) {
    }

    #[Route('/', name: 'cash_transaction_index', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $company = $this->companyService->getActiveCompany();
        $companyId = (string) $company->getId();
        try {
            $filters = CashTransactionFilters::fromQuery($request->query->all());
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('cash_transaction_index');
        }
        $selectedCounterpartyId = $filters['counterpartyId'] ?? null;

        return $this->render('transaction/index.html.twig', ['props' => [
            'csrfToken' => $this->csrf->getToken(CashApiCsrfListener::TOKEN_ID)->getValue(),
            'canWrite' => $this->isGranted(ModuleAccess::FINANCE_WRITE),
            'accounts' => array_map(
                static fn ($account): array => ['id' => (string) $account->getId(), 'name' => $account->getName()],
                $this->accountRepo->findBy(['company' => $company]),
            ),
            'projectPairs' => $this->isGranted(ModuleAccess::FINANCE_WRITE) ? $this->projectPairs($companyId) : [],
            'categories' => array_map(
                static fn ($category): array => ['id' => (string) $category->getId(), 'name' => $category->getName(), 'flow' => CashflowCategoryTreeBuilder::flow($category), 'level' => $category->getLevel(), 'parentId' => $category->getParent()?->getId()],
                $this->categoryRepo->findTreeByCompany($company),
            ),
            'currencies' => FiatCurrency::values(),
            'counterparties' => $this->counterpartiesBeforeSearch($companyId, \is_string($selectedCounterpartyId) ? $selectedCounterpartyId : null),
            // Напоминание о проверке статей за прошлый месяц (docs/tasks/cash-category-monthly-review).
            'reviewOverdueLabel' => $this->reviewQuery->overdueMonth($companyId, $this->clock->now())?->label(),
        ]]);
    }

    /** @return list<array{project_id:string,center_id:string,label:string}> */
    private function projectPairs(string $companyId): array
    {
        $projects = $this->companies->listProjectDirections($companyId);
        $leaves = [];
        foreach ($projects as $i => $project) {
            if (($projects[$i + 1]->level ?? 0) <= $project->level) {
                $leaves[$project->id] = $project->name;
            }
        }
        $items = [];
        foreach ($this->centers->getActivePairs($companyId) as $pair) {
            if (isset($leaves[$pair->projectDirectionId])) {
                $items[] = ['project_id' => $pair->projectDirectionId, 'center_id' => $pair->responsibilityCenterId, 'label' => $leaves[$pair->projectDirectionId].' · '.$pair->responsibilityCenterName];
            }
        }

        return $items;
    }

    /**
     * Окно «Контрагент» до ввода: выбранный в фильтре (даже архивный — поиск архивных не отдаёт,
     * а подпись и «снять» нужны) и первые 20 неархивных по показанному названию.
     *
     * @return list<array{id: string, label: string, hint: string}>
     */
    private function counterpartiesBeforeSearch(string $companyId, ?string $selectedId): array
    {
        $choices = $this->counterpartyFacade->getSelectable($companyId, $selectedId);
        $selected = array_values(array_filter($choices, static fn (CounterpartyChoiceDTO $c): bool => $c->id === $selectedId));
        $others = array_values(array_filter($choices, static fn (CounterpartyChoiceDTO $c): bool => !$c->isArchived && $c->id !== $selectedId));
        usort($others, static fn (CounterpartyChoiceDTO $a, CounterpartyChoiceDTO $b): int => $a->shownName() <=> $b->shownName());

        return array_map(
            static fn (CounterpartyChoiceDTO $c): array => ['id' => $c->id, 'label' => $c->shownName(), 'hint' => $c->inn ?? ''],
            [...$selected, ...\array_slice($others, 0, self::COUNTERPARTIES_BEFORE_SEARCH)],
        );
    }
}
