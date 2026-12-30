<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transfer;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Новый перевод» — оболочка острова cash-transfer-pages, данные и запись — /api/cash/transfers. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transfers')]
final class CashTransferNewController extends AbstractController
{
    #[Route('/new', name: 'cash_transfer_new', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/transfer/page.html.twig', ['page' => 'new', 'title' => 'Новый перевод между счетами', 'crumb' => 'Новый перевод', 'props' => []]);
    }
}
