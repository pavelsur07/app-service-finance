<?php

declare(strict_types=1);

namespace App\Deals\Controller\Api;

use App\Company\Security\ModuleAccess;
use App\Deals\Api\Request\DealListRequest;
use App\Deals\Api\Response\DealListResponse;
use App\Deals\Api\Response\DealRowResponse;
use App\Deals\Entity\Deal;
use App\Deals\Repository\DealRepository;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Страница реестра сделок для React-острова `deals-list`. Ошибки — DealsExceptionListener. */
#[OA\Tag(name: 'Deals')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::DEALS_READ)]
#[Route('/api/deals', name: 'api_deal_list', methods: ['GET'])]
final class DealListController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly DealRepository $deals,
    ) {
    }

    #[OA\Get(summary: 'Реестр сделок активной компании', tags: ['Deals'])]
    #[OA\Response(response: 200, description: 'Страница сделок', content: new OA\JsonContent(ref: new Model(type: DealListResponse::class)))]
    #[OA\Response(response: 401, description: 'Нет входа')]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Сделки»')]
    #[OA\Response(response: 422, description: 'Неверные фильтры: {error: {code: validation_failed, message, fields}}')]
    public function __invoke(
        #[MapQueryString(validationFailedStatusCode: 422)] DealListRequest $request = new DealListRequest(),
    ): JsonResponse {
        $pager = $this->deals->findListForCompany($this->companyService->getActiveCompany(), $request->filter());
        $rows = array_map(
            static fn (Deal $deal): DealRowResponse => DealRowResponse::fromDeal($deal),
            array_values(iterator_to_array($pager->getCurrentPageResults())),
        );

        return $this->json((new DealListResponse($rows, $pager->getNbResults(), $request->page, $request->limit))->toArray());
    }
}
