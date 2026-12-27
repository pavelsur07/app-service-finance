<?php

declare(strict_types=1);

namespace App\MarketplaceSalesPlan\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\MarketplaceSalesPlan\Api\Request\FillSalesPlanRequest;
use App\MarketplaceSalesPlan\Application\DTO\SalesPlanPageRow;
use App\MarketplaceSalesPlan\Application\FillSalesPlanMonthAction;
use App\MarketplaceSalesPlan\Application\Service\SalesPlanPageBuilder;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** «Заполнить месяц» и «Разложить по дням»: одинаковый план отмеченным или всем листингам фильтра. CSRF — `X-CSRF-Token`. */
#[OA\Tag(name: 'Marketplace Sales Plan')]
#[IsGranted(ModuleAccess::MARKETPLACE_WRITE)]
#[Route('/api/marketplace-sales-plan/plan/fill', name: 'api_marketplace_sales_plan_plan_fill', methods: ['POST'])]
final class FillPlanController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly SalesPlanPageBuilder $pages,
        private readonly FillSalesPlanMonthAction $fill,
        private readonly ClockInterface $clock,
    ) {
    }

    #[OA\Post(summary: 'Заполнить месяц плана', tags: ['Marketplace Sales Plan'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: FillSalesPlanRequest::class)))]
    #[OA\Response(response: 200, description: 'Записано', content: new OA\JsonContent(required: ['month_label', 'listings', 'cells'], properties: [
        new OA\Property(property: 'month_label', type: 'string', example: 'декабрь 2026'),
        new OA\Property(property: 'listings', type: 'integer'),
        new OA\Property(property: 'cells', description: 'Записей «листинг × день»', type: 'integer'),
    ]))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 409, description: 'Активная компания сменилась')]
    #[OA\Response(response: 422, description: 'Неверные значения или листинг не компании; ничего не записано')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] FillSalesPlanRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $request->assertCompany($companyId);
        $filter = $request->filter($this->clock->now());
        $listingIds = $request->all
            ? array_map(static fn (SalesPlanPageRow $row): string => $row->listingId, $this->pages->rows($companyId, $filter))
            : array_values(array_unique(array_map(strtolower(...), $request->listing_ids)));
        $cells = ($this->fill)($request->command($companyId, $listingIds, $filter));

        return $this->json(['month_label' => $filter->monthLabel(), 'listings' => \count($listingIds), 'cells' => $cells]);
    }
}
