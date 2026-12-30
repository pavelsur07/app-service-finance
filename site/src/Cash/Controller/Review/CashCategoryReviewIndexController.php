<?php

declare(strict_types=1);

namespace App\Cash\Controller\Review;

use App\Cash\Application\Service\Category\CashflowCategoryTreeBuilder;
use App\Cash\Http\CashCategoryReviewPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вкладка «Проверка» — оболочка острова cash-operations-pages, данные — /api/cash/category-review. */
#[IsGranted('ROLE_USER')]
#[Route('/finance/cash-transactions/review', name: 'cash_category_review_index', methods: ['GET'])]
final class CashCategoryReviewIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashCategoryReviewPage $page,
    ) {
    }

    #[IsGranted(ModuleAccess::FINANCE_READ)]
    public function __invoke(): Response
    {
        return $this->render('cash/transaction/operations_island.html.twig', ['page' => 'review', 'title' => 'Проверка статей ДДС', 'props' => [
            'categories' => CashflowCategoryTreeBuilder::flat($this->page->categories($this->companyService->getActiveCompany())),
        ]]);
    }
}
