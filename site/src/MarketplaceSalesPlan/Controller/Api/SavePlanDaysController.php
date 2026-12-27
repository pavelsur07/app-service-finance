<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\SaveSalesPlanDaysRequest;
use App\MarketplaceSalesPlan\Api\Response\SalesPlanChangesResponse;
use App\MarketplaceSalesPlan\Application\SaveSalesPlanDaysAction;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\Requirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Сохранить дни» панели «План»: только изменённые дни месяца одного листинга. CSRF — `X-CSRF-Token`. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
#[Route('/api/marketplace-sales-plan/plan/listings/{id}/days', name: 'api_marketplace_sales_plan_plan_listing_days', requirements: ['id' => Requirement::UUID], methods: ['POST'])]
final class SavePlanDaysController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SaveSalesPlanDaysAction $save,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Post(summary: 'Сохранить дни плана листинга', tags: ['Marketplace Sales Plan'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: SaveSalesPlanDaysRequest::class)))]
    #[OA\Response(response: 200, description: 'Записано; все нули — изменений не было', content: new OA\JsonContent(ref: new Model(type: SalesPlanChangesResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'План изменили в другом месте: {error: {code: plan_changed, message}}')]
    #[OA\Response(response: 422, description: 'Неверные значения или листинг не компании; ничего не записано')]
    public function __invoke(string $id, #[MapRequestPayload(validationFailedStatusCode: 422)] SaveSalesPlanDaysRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();

        return $this->json((new SalesPlanChangesResponse(($this->save)($request->command($companyId, $id, $this->clock->now()))))->toArray());
    }
}
