<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Экран «Эталон группы». */
#[IsGranted('ROLE_USER')]
#[Route('/cashflow-categories')]
final class CashflowGroupChartController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
    ) {
    }

    #[Route('/group-chart', name: 'cashflow_group_chart', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cashflow_category/page.html.twig', [
            'page' => 'group-chart',
            'title' => 'Эталон группы — статьи ДДС',
            'companyId' => (string) $this->companyService->getActiveCompany()->getId(),
        ]);
    }
}
