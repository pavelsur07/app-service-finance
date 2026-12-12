<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionBulkDeleteRequest;
use App\Cash\Application\Transaction\BulkDeleteCashTransactionsAction;
use App\Company\Security\ModuleAccess;
use App\Shared\Audit\AuditContextProvider;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Удаление выбранных: всё или ничего (чужой, удалённый id или перевод в пачке — 422, ничего не удалено).
 */
#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/bulk-delete', name: 'api_cash_transaction_bulk_delete', methods: ['POST'])]
final class CashTransactionBulkDeleteApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly BulkDeleteCashTransactionsAction $delete,
        private readonly AuditContextProvider $audit,
    ) {
    }

    #[OA\Post(summary: 'Удалить выбранные операции ДДС', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionBulkDeleteRequest::class)))]
    #[OA\Response(response: 200, description: 'Удалено', content: new OA\JsonContent(required: ['deleted'], properties: [new OA\Property(property: 'deleted', type: 'integer')]))]
    #[OA\Response(response: 403, description: 'Нет права записи или неверный X-CSRF-Token')]
    #[OA\Response(response: 422, description: 'Неверный список или правило удаления')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashTransactionBulkDeleteRequest $request): JsonResponse
    {
        $deleted = ($this->delete)($this->companyService->getActiveCompany(), $request->ids, $this->audit->getActorUserId());

        return $this->json(['deleted' => $deleted]);
    }
}
