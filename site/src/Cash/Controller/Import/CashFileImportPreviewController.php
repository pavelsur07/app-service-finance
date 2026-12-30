<?php

declare(strict_types=1);

namespace App\Cash\Controller\Import;

use App\Cash\Http\CashFileImportPage;
use App\Cash\Http\CashImportSession;
use App\Shared\Service\ActiveCompanyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** План импорта файла — оболочка острова cash-import-pages, данные — /api/cash/import. */
#[IsGranted('ROLE_USER')]
#[Route('/cash/import/file')]
final class CashFileImportPreviewController extends AbstractController
{
    public function __construct(
        private readonly CashImportSession $importSession,
        private readonly ActiveCompanyService $companyService,
    ) {
    }

    #[Route('/preview', name: 'cash_file_import_preview', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        // Импорт этого файла уже запущен: «Назад» браузера ведёт к результату, а не к старому плану.
        $jobId = $this->importSession->read($request->getSession(), $this->companyService->getActiveCompany(), CashFileImportPage::SESSION_KEY)?->payload['committed_job_id'] ?? null;
        if (is_string($jobId)) {
            return $this->redirectToRoute('cash_file_import_result', ['id' => $jobId]);
        }

        return $this->render('cash/import/page.html.twig', ['page' => 'file-preview', 'title' => 'Предпросмотр импорта', 'props' => []]);
    }
}
