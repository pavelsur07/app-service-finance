<?php

declare(strict_types=1);

namespace App\Finance\Controller\Api\PLCategory;

use App\Company\Security\ModuleAccess;
use App\Finance\Api\Response\PLCategoryImportPreview;
use App\Finance\Application\Service\PLCategoryTreeFileReader;
use App\Finance\Infrastructure\Http\PLCategoryImport;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Ничего не пишет. */
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/finance/pl-categories/import/preview', name: 'api_finance_pl_categories_import_file_preview', methods: ['POST'])]
final class PreviewPLCategoryFileController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly PLCategoryImport $import,
    ) {
    }

    #[OA\Post(summary: 'Предпросмотр импорта из файла выгрузки', tags: ['Finance'])]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['import_file'], properties: [new OA\Property(property: 'import_file', type: 'string', format: 'binary')])))]
    #[OA\Response(response: 200, description: 'План в каждом доступном режиме', content: new OA\JsonContent(ref: new Model(type: PLCategoryImportPreview::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный CSRF')]
    #[OA\Response(response: 422, description: 'domain_rule_violated — файл не выбран, больше 1 МБ, повреждён или импорт невозможен')]
    public function __invoke(Request $request): JsonResponse
    {
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile) {
            throw new \DomainException('Файл не выбран.');
        }
        if (!$file->isValid()) {
            throw new \DomainException(sprintf('Файл не загружен: %s', $file->getErrorMessage()));
        }
        // До чтения: иначе великоватый файл сначала целиком окажется в памяти.
        if ($file->getSize() > PLCategoryTreeFileReader::MAX_BYTES) {
            throw new \DomainException(sprintf('Файл слишком большой, максимум — %d КБ.', PLCategoryTreeFileReader::MAX_BYTES / 1024));
        }

        return $this->json($this->import->previewFile($this->activeCompany->getActiveCompany(), $file->getClientOriginalName(), $file->getContent()));
    }
}
