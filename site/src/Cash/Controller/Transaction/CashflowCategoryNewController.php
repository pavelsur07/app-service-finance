<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Форма новой статьи; `?parent=` — «Добавить вложенную». */
#[IsGranted('ROLE_USER')]
#[Route('/cashflow-categories')]
final class CashflowCategoryNewController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
    ) {
    }

    #[Route('/new', name: 'cashflow_category_new', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        return $this->render('cashflow_category/page.html.twig', [
            'page' => 'new',
            'title' => 'Новая статья ДДС',
            'companyId' => (string) $this->companyService->getActiveCompany()->getId(),
            'parent' => $request->query->getString('parent'),
        ]);
    }
}
