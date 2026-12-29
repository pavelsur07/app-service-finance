<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Новая операция ДДС» — оболочка острова cash-operation-pages, данные и запись — /api/cash/transactions. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions')]
final class CashTransactionNewController extends AbstractController
{
    #[Route('/new', name: 'cash_transaction_new', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/transaction/operation_island.html.twig', ['page' => 'new', 'title' => 'Новая операция ДДС', 'crumb' => 'Новая', 'props' => []]);
    }
}
