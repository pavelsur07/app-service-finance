<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Transaction\CashTransactionAutoRuleRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Проверка автоправила — оболочка острова (страница `check`), расчёт — `GET /api/cash/auto-rules/{id}/check`. */
#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleCheckController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAutoRuleRepository $ruleRepo,
    ) {
    }

    #[Route('/{id}/check', name: 'cash_transaction_auto_rule_check', methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $company = $this->companyService->getActiveCompany();
        $rule = $this->ruleRepo->findOneByIdAndCompanyId($id, (string) $company->getId()) ?? throw $this->createNotFoundException();

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'check', 'title' => 'Проверка правила — '.$rule->getName(), 'props' => ['ruleId' => $id]]);
    }
}
