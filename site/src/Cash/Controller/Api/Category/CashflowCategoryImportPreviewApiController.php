<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Category;

use App\Cash\Api\Response\CashflowCategoryImportPreview;
use App\Cash\Application\Category\ImportCashflowCategoryTreeAction;
use App\Cash\Exception\InvalidCashImportFileException;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Предпросмотр загрузки дерева статей ДДС из JSON. Ничего не пишет. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/cashflow-categories/import/preview', name: 'api_cash_cashflow_categories_import_preview', methods: ['POST'])]
final class CashflowCategoryImportPreviewApiController extends AbstractController
{
    private const int MAX_BYTES = 1_048_576;

    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ImportCashflowCategoryTreeAction $import,
    ) {
    }

    #[OA\Post(summary: 'Предпросмотр загрузки дерева статей ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['import_file'], properties: [new OA\Property(property: 'import_file', type: 'string', format: 'binary')])))]
    #[OA\Response(response: 200, description: 'План загрузки или список ошибок файла', content: new OA\JsonContent(ref: new Model(type: CashflowCategoryImportPreview::class)))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'cash_import_file_invalid — файл не выбран, больше 1 МБ или не JSON')]
    public function __invoke(Request $request): JsonResponse
    {
        $file = $request->files->get('import_file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InvalidCashImportFileException('Не удалось загрузить файл. Выберите файл выгрузки и повторите.');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new InvalidCashImportFileException('Файл больше 1 МБ.');
        }
        try {
            $payload = json_decode($file->getContent(), true, 32, \JSON_THROW_ON_ERROR);
            // И обратно: число вне диапазона (1e999) разбирается, но не кодируется.
            $json = json_encode($payload, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        } catch (\JsonException) {
            throw new InvalidCashImportFileException('Файл не JSON или повреждён.');
        }

        return $this->json(CashflowCategoryImportPreview::fromPlan(
            $file->getClientOriginalName(),
            $json,
            $this->import->preview($this->companyService->getActiveCompany(), $payload),
        ));
    }
}
