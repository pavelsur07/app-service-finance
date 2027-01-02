<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashAuditRequest;
use App\Cash\Api\Response\CashTransactionAuditListResponse;
use App\Cash\Infrastructure\Query\CashTransactionAuditQuery;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Вкладка «История» раздела «Операции ДДС». */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_READ)]
#[Route('/api/cash/transactions/audit', name: 'api_cash_transaction_audit', methods: ['GET'])]
final class CashTransactionAuditApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionAuditQuery $query,
    ) {
    }

    #[OA\Get(summary: 'История изменений операций ДДС', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Страница по 50 строк, новые — первыми', content: new OA\JsonContent(ref: new Model(type: CashTransactionAuditListResponse::class)))]
    #[OA\Response(response: 403, description: 'Нет доступа к модулю «Финансы»')]
    #[OA\Response(response: 404, description: 'Автор не найден в истории компании')]
    #[OA\Response(response: 422, description: 'Неверные фильтры истории')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashAuditRequest $request = new CashAuditRequest()): JsonResponse
    {
        $companyId = (string) $this->companyService->getActiveCompany()->getId();

        return $this->json($this->query->page($companyId, $request)->toArray());
    }
}
