<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Загрузка дерева статей из JSON. */
#[IsGranted('ROLE_USER')]
#[Route('/cashflow-categories')]
final class CashflowCategoryImportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
    ) {
    }

    #[Route('/import', name: 'cashflow_category_import', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cashflow_category/page.html.twig', [
            'page' => 'import',
            'title' => 'Загрузка статей ДДС из JSON',
            'companyId' => (string) $this->companyService->getActiveCompany()->getId(),
        ]);
    }
}
