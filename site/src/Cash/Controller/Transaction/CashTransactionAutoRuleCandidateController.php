<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Кандидаты автоправил — оболочка острова (страница `candidates`), данные — `GET /api/cash/auto-rules/candidates`. */
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route(
    '/cash-transaction-auto-rules/candidates',
    name: 'cash_transaction_auto_rule_candidates',
    methods: ['GET'],
)]
final class CashTransactionAutoRuleCandidateController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompanyService,
    ) {
    }

    public function __invoke(): Response
    {
        $this->activeCompanyService->getActiveCompany();

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'candidates', 'title' => 'Кандидаты автоправил ДДС', 'props' => []]);
    }
}
