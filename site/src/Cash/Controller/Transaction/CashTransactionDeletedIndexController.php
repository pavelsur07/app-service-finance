<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вкладка «Удалённые» — оболочка острова cash-operations-pages, данные — GET /api/cash/transactions/deleted. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionDeletedIndexController extends AbstractController
{
    #[Route('/deleted', name: 'cash_transaction_deleted_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/transaction/operations_island.html.twig', ['page' => 'deleted', 'title' => 'Удалённые транзакции ДДС', 'props' => []]);
    }
}
