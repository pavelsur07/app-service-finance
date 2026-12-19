<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionBulkDeleteRequest;
use App\Cash\Application\Transaction\RestoreCashTransactionsAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/restore', name: 'api_cash_transaction_restore', methods: ['POST'])]
final class CashTransactionRestoreApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly RestoreCashTransactionsAction $action,
    ) {
    }

    #[OA\Post(summary: 'Восстановить операции', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionBulkDeleteRequest::class)))]
    #[OA\Response(response: 200, description: 'Восстановить операции', content: new OA\JsonContent(required: ['restored'], properties: [new OA\Property(property: 'restored', type: 'integer')]))]
    #[OA\Response(response: 403, description: 'Нет права записи')]
    #[OA\Response(response: 422, description: 'Неверные данные')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashTransactionBulkDeleteRequest $request): JsonResponse
    {
        return $this->json(['restored' => ($this->action)($this->companyService->getActiveCompany(), $request->ids)]);
    }
}
