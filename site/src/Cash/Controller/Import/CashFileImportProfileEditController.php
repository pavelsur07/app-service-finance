<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Правка профиля импорта — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/import/file/profiles')]
final class CashFileImportProfileEditController extends AbstractController
{
    #[Route('/{id}/edit', name: 'cash_file_import_profile_edit', requirements: ['id' => Requirement::UUID], methods: ['GET'])]
    public function __invoke(string $id): Response
    {
        return $this->render('cash/import/page.html.twig', ['page' => 'profile-edit', 'title' => 'Профиль импорта', 'props' => ['id' => $id]]);
    }
}
