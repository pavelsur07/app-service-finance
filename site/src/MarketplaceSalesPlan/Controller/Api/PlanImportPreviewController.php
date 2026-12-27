<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanImportPreviewResponse;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanFileRow;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\MarketplaceSalesPlan\Exception\InvalidSalesPlanException;
use App\MarketplaceSalesPlan\Infrastructure\Xlsx\SalesPlanXlsxReader;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Загрузить план»: файл по дням → предпросмотр (новые, изменённые, удаляемые дни, строки с ошибками) без записи.
 * Строки с заполненными штуками остров возвращает на «Применить» вместе с отпечатком. CSRF — `X-CSRF-Token`.
 */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
#[Route('/api/marketplace-sales-plan/plan/import', name: 'api_marketplace_sales_plan_plan_import', methods: ['POST'])]
final class PlanImportPreviewController extends AbstractController
{
    private const int MAX_FILE_BYTES = 10 * 1024 * 1024;

    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanXlsxReader $reader,
        private readonly ImportSalesPlanAction $import,
    ) {
    }

    #[OA\Post(summary: 'Проверить файл плана', tags: ['Marketplace Sales Plan'])]
    #[OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['file'], properties: [
        new OA\Property(property: 'file', description: 'xlsx из «Скачать план», до 10 МБ', type: 'string', format: 'binary'),
    ])))]
    #[OA\Response(response: 200, description: 'Что изменится', content: new OA\JsonContent(ref: new Model(type: SalesPlanImportPreviewResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Файл не загружен, не xlsx, больше 10 МБ или без нужных колонок')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new InvalidSalesPlanException('Файл не загружен.');
        }
        if ('xlsx' !== strtolower($file->getClientOriginalExtension())) {
            throw new InvalidSalesPlanException('Нужен файл xlsx — скачайте его кнопкой «Скачать план».');
        }
        if ($file->getSize() > self::MAX_FILE_BYTES) {
            throw new InvalidSalesPlanException('Файл больше 10 МБ. Разбейте его на части.');
        }
        $rows = array_values(array_filter($this->reader->read($file->getPathname()), static fn (SalesPlanFileRow $row): bool => '' !== $row->qty));

        return $this->json((new SalesPlanImportPreviewResponse($file->getClientOriginalName(), $rows, ($this->import)($companyId, $rows)))->toArray());
    }
}
