<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Журнал импортов — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/import-logs')]
final class ImportLogController extends AbstractController
{
    #[Route('', name: 'import_logs_index', methods: ['GET'])]
    public function __invoke(): Response
    {
        return $this->render('cash/import/page.html.twig', ['page' => 'logs', 'title' => 'Журнал импортов', 'props' => []]);
    }
}
