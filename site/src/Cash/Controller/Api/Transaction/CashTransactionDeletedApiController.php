<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashPageRequest;
use App\Cash\Api\Response\CashDeletedTransactionListResponse;
use App\Cash\Infrastructure\Query\CashDeletedTransactionQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вкладка «Удалённые» раздела «Операции ДДС»; восстановление — POST /api/cash/transactions/restore. */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions/deleted', name: 'api_cash_transaction_deleted', methods: ['GET'])]
final class CashTransactionDeletedApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashDeletedTransactionQuery $query,
    ) {
    }

    #[OA\Get(summary: 'Удалённые операции ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница по 50 строк, новые — первыми', content: new OA\JsonContent(ref: new Model(type: CashDeletedTransactionListResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 422, description: 'Неверный номер страницы')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashPageRequest $request = new CashPageRequest()): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();

        return $this->json($this->query->page($companyId, $request->page)->toArray());
    }
}
