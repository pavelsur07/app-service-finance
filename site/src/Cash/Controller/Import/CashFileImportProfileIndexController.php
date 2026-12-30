<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Профили импорта — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/import/file/profiles')]
final class CashFileImportProfileIndexController extends AbstractController
{
    #[Route('', name: 'cash_file_import_profile_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/import/page.html.twig', ['page' => 'profiles', 'title' => 'Профили импорта', 'props' => []]);
    }
}
