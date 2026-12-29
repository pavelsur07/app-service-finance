<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Accounts\MoneyAccountRepository;
use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вкладка «Авто-правило применено» — оболочка острова cash-operations-pages, запуски — /api/cash/auto-rule-runs. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/finance/cash-transactions')]
final class CashAutoRuleApplyPageController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $rules,
        private readonly MoneyAccountRepository $accounts,
    ) {
    }

    #[Route('/auto-rule-apply', name: 'cash_transaction_auto_rule_apply_page', methods: ['GET'])]
    public function __invoke(): Response
    {
        $company = $this->companyService->getActiveCompany();
        $today = new \DateTimeImmutable('today');

        return $this->render('cash/transaction/operations_island.html.twig', ['page' => 'auto-rule-apply', 'title' => 'Пересчёт автоправил ДДС', 'props' => [
            'accounts' => array_map(
                static fn ($account): array => ['id' => (string) $account->getId(), 'name' => $account->getName().' · '.$account->getCurrency()],
                $this->accounts->findByFilters($company, null, null, null, null, ['name' => \SortDirection::Ascending]),
            ),
            'rules' => array_map(
                static fn ($rule): array => ['id' => (string) $rule->getId(), 'name' => $rule->getName()],
                array_values($this->rules->findActiveByCompany($company)),
            ),
            'defaultPeriod' => ['from' => $today->format('Y').'-01-01', 'to' => $today->format('Y-m-d')],
        ]]);
    }
}
