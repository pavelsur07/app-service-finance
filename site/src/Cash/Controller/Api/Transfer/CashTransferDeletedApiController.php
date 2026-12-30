<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transfer;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashDeletedTransferListResponse;
use App\Cash\Repository\Transfer\CashTransferRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Удалённые переводы; восстановление — POST /api/cash/transfers/{id}/restore. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transfers/deleted', name: 'api_cash_transfer_deleted', methods: ['GET'])]
final class CashTransferDeletedApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransferRepository $transfers,
    ) {
    }

    #[OA\Get(summary: 'Удалённые переводы', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница по 50 строк, новые — первыми', content: new OA\JsonContent(ref: new Model(type: CashDeletedTransferListResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверный номер страницы')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashPageRequest $request = new CashPageRequest()): JsonResponse
    {
        $pager = $this->transfers->paginateDeletedByCompanyId((string) $this->companyService->getActiveCompany()->getId(), $request->page, CashPageRequest::LIMIT);

        return $this->json((new CashDeletedTransferListResponse(
            array_values(iterator_to_array($pager->getCurrentPageResults())),
            $pager->getNbResults(),
            $request->page,
            CashPageRequest::LIMIT,
        ))->toArray());
    }
}
