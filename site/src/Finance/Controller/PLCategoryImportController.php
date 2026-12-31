<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Импорт дерева статей; предпросмотр по адресу — ?source=template|marketplace или ?sourceCompanyId=. */
#[IsGranted('ROLE_USER')]
final class PLCategoryImportController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
    ) {
    }

    #[Route('/pl-categories/import', name: 'pl_category_import', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->render('pl_category/page.html.twig', [
            'page' => 'import',
            'title' => 'Импорт категорий ОПиУ',
            'companyId' => $companyId,
            'source' => (string) $request->query->get('source'),
            'sourceCompanyId' => (string) $request->query->get('sourceCompanyId'),
        ]);
    }
}
