<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вкладка «История» — оболочка острова cash-operations-pages, данные — GET /api/cash/transactions/audit. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/transactions')]
final class CashTransactionAuditController extends AbstractController
{
    #[Route('/audit', name: 'cash_transaction_audit_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/transaction/operations_island.html.twig', ['page' => 'audit', 'title' => 'История транзакций ДДС', 'props' => []]);
    }
}
