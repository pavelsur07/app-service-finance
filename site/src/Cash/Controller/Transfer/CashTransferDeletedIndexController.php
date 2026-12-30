<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transfer;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Удалённые переводы» — оболочка острова cash-transfer-pages, данные — GET /api/cash/transfers/deleted. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transfers')]
final class CashTransferDeletedIndexController extends AbstractController
{
    #[Route('/deleted', name: 'cash_transfer_deleted_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/transfer/page.html.twig', ['page' => 'deleted', 'title' => 'Удалённые переводы ДДС', 'crumb' => null, 'props' => []]);
    }
}
