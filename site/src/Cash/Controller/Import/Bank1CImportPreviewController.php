<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Предпросмотр выписки 1С и итог импорта — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/import/bank1c')]
final class Bank1CImportPreviewController extends AbstractController
{
    #[Route('/preview', name: 'cash_bank1c_import_preview', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/import/page.html.twig', ['page' => 'bank1c-preview', 'title' => 'Предпросмотр выписки 1С', 'props' => []]);
    }
}
