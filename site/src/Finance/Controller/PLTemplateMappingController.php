<?php

declare(strict_types=1);

namespace App\Finance\Controller;

use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Сопоставить с шаблоном»: свои статьи для статей шаблона ОПиУ. */
#[IsGranted('ROLE_USER')]
final class PLTemplateMappingController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
    ) {
    }

    #[Route('/pl-categories/import/template-mapping', name: 'pl_category_template_mapping', methods: ['GET'])]
    public function __invoke(): Response
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->render('pl_category/page.html.twig', [
            'page' => 'template-mapping',
            'title' => 'Сопоставить с шаблоном ОПиУ',
            'companyId' => $companyId,
        ]);
    }
}
