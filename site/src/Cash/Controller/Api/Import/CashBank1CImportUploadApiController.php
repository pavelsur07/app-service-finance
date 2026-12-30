<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Import;

use App\Cash\Exception\InvalidCashImportFileException;
use App\Cash\Http\Bank1CImportPage;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Загрузка выписки 1С: разбор в сессию, операции ещё не пишутся. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/import/bank1c', name: 'api_cash_import_bank1c_upload', methods: ['POST'])]
final class CashBank1CImportUploadApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly Bank1CImportPage $page,
    ) {
    }

    #[OA\Post(summary: 'Загрузить выписку 1С', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['import_file'], properties: [new OA\Property(property: 'import_file', type: 'string', format: 'binary')])))]
    #[OA\Response(response: 204, description: 'Предпросмотр готов')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'cash_import_file_invalid — файл не прочитан, в выписке нет счёта или у компании нет такого активного счёта')]
    public function __invoke(Request $request): JsonResponse
    {
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InvalidCashImportFileException('Не удалось загрузить файл. Выберите файл выписки и повторите.');
        }
        $request->getSession()->set(Bank1CImportPage::SESSION_KEY, $this->page->parse($this->companyService->getActiveCompany(), $file->getPathname(), $file->getClientOriginalName()));

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }
}
