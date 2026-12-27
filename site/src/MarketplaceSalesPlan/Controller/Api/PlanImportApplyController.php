<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\ApplySalesPlanImportRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanChangesResponse;
use App\MarketplaceSalesPlan\Application\ImportSalesPlanAction;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * «Применить» предпросмотр файла плана: строки пересчитываются под блокировкой и пишутся, только если план совпал
 * с показанным (отпечаток). CSRF — `X-CSRF-Token`.
 */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
#[Route('/api/marketplace-sales-plan/plan/import/apply', name: 'api_marketplace_sales_plan_plan_import_apply', methods: ['POST'])]
final class PlanImportApplyController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly ImportSalesPlanAction $import,
    ) {
    }

    #[OA\Post(summary: 'Применить проверенный файл плана', tags: ['Marketplace Sales Plan'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ApplySalesPlanImportRequest::class)))]
    #[OA\Response(response: 200, description: 'Записано; все нули — план уже совпадает с файлом', content: new OA\JsonContent(ref: new Model(type: SalesPlanChangesResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'План изменили в другом месте: {error: {code: plan_changed, message}}')]
    #[OA\Response(response: 422, description: 'Данные предпросмотра повреждены')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] ApplySalesPlanImportRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->json((new SalesPlanChangesResponse(($this->import)($companyId, $request->fileRows(), $request->fingerprint)))->toArray());
    }
}
