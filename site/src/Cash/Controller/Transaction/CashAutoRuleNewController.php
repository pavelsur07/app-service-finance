<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Новое автоправило — оболочка острова (страница `form`): черновик, проверку и сохранение остров ведёт через
 * `/api/cash/auto-rules/form|preview|save`. Доступ к финансам на чтение (в т.ч. для `?candidate`, `?fromTransaction` и `?fromBatch`)
 * проверяет модульный гейт Cash.
 */
#[IsGranted('ROLE_USER')]
#[Route('/cash-transaction-auto-rules')]
final class CashAutoRuleNewController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
    ) {
    }

    #[Route('/new', name: 'cash_transaction_auto_rule_new', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $this->companyService->getActiveCompany();
        $query = array_filter([
            'candidate' => $request->query->getString('candidate'),
            'fromTransaction' => trim($request->query->getString('fromTransaction')),
            'fromBatch' => trim($request->query->getString('fromBatch')),
        ], static fn (string $value): bool => '' !== $value);

        return $this->render('cash_transaction_auto_rule/island.html.twig', ['page' => 'form', 'title' => 'Новое автоправило', 'props' => ['query' => (object) $query]]);
    }
}
