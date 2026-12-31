<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Finance\Repository\PLCategoryRepository;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Форма правки статьи. */
#[IsGranted('ROLE_USER')]
final class PLCategoryEditController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryRepository $categories,
    ) {
    }

    #[Route('/pl-categories/{id}/edit', name: 'pl_category_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $this->categories->findOneForCompany($id, $companyId) ?? throw $this->createNotFoundException();

        return $this->render('pl_category/page.html.twig', [
            'page' => 'edit',
            'title' => 'Редактирование статьи ОПиУ',
            'companyId' => $companyId,
            'id' => $id,
        ]);
    }
}
