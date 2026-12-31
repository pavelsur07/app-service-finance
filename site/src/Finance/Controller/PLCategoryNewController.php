<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Форма новой статьи; ?parent= — «Добавить вложенную». */
#[IsGranted('ROLE_USER')]
final class PLCategoryNewController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
    ) {
    }

    #[Route('/pl-categories/new', name: 'pl_category_new', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->render('pl_category/page.html.twig', [
            'page' => 'new',
            'title' => 'Новая статья ОПиУ',
            'companyId' => $companyId,
            'parent' => (string) $request->query->get('parent'),
        ]);
    }
}
