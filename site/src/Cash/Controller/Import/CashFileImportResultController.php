<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ход и результат импорта файла — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/import/file')]
final class CashFileImportResultController extends AbstractController
{
    #[Route('/result/{id}', name: 'cash_file_import_result', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        return $this->render('cash/import/page.html.twig', ['page' => 'file-result', 'title' => 'Результат импорта', 'props' => ['id' => $id]]);
    }
}
