<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\ChargeTypeListRequest;
use App\Deals\Api\Response\ChargeTypeListResponse;
use App\Deals\Api\Response\ChargeTypeRowResponse;
use App\Deals\Repository\ChargeTypeRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Страница справочника «Типы расходов» для React-острова `charge-types`. Ошибки — DealsExceptionListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_READ)]
#[Route('/api/deals/charge-types', name: 'api_deal_charge_type_list', methods: ['GET'])]
final class ChargeTypeListController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly ChargeTypeRepository $chargeTypes,
    ) {
    }

    #[OA\Get(summary: 'Типы расходов сделок активной компании', tags: ['Deals'])]
    #[OA\Response(response: 200, description: 'Страница типов расходов', content: new OA\JsonContent(ref: new Model(type: ChargeTypeListResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Сделки»')]
    #[OA\Response(response: 422, description: 'Неверный фильтр: {error: {code: validation_failed, message, fields}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] ChargeTypeListRequest $request = new ChargeTypeListRequest(),
    ): JsonResponse {
        $result = $this->chargeTypes->findListForCompany((string) $this->companyService->getActiveCompany()->getId(), $request->active(), $request->page, $request->limit, $request->kind, $request->q);
        $counts = $result['counts'];
        $total = match ($request->active()) {
            true => $counts['active'],false => $counts['inactive'],null => array_sum($counts),
        };
        $rows = array_map(ChargeTypeRowResponse::fromChargeType(...), $result['items']);

        return $this->json((new ChargeTypeListResponse($rows, $total, $request->page, $request->limit, $counts))->toArray());
    }
}
