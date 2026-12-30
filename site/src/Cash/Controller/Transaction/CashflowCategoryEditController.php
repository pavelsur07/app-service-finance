<?php

declare(strict_types=1);

namespace App\Cash\Controller\Transaction;

use App\Cash\Repository\Transaction\CashflowCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Форма правки статьи. */
#[IsGranted('ROLE_USER')]
#[Route('/cashflow-categories')]
final class CashflowCategoryEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashflowCategoryRepository $categories,
    ) {
    }

    #[Route('/{id}/edit', name: 'cashflow_category_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();
        $this->categories->findOneByIdAndCompanyId($id, $companyId) ?? throw $this->createNotFoundException();

        return $this->render('cashflow_category/page.html.twig', [
            'page' => 'edit',
            'title' => 'Редактирование статьи ДДС',
            'companyId' => $companyId,
            'id' => $id,
        ]);
    }
}
