<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Дерево статей ОПиУ. */
#[IsGranted('ROLE_USER')]
final class PLCategoryIndexController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
    ) {
    }

    #[Route('/pl-categories/', name: 'pl_category_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->render('pl_category/page.html.twig', [
            'page' => 'index',
            'title' => 'Категории ОПиУ',
            'companyId' => $companyId,
        ]);
    }
}
