<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionListRequest;
use App\Cash\Repository\Transaction\CashTransactionRepository;
use App\Company\Security\ModuleAccess;
use App\Shared\Service\ActiveCompanyService;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[OA\Tag(name: 'Cash')]
#[IsGranted('ROLE_USER')]
#[IsGranted(ModuleAccess::FINANCE_WRITE)]
#[Route('/api/cash/transactions/ids', name: 'api_cash_transaction_ids', methods: ['GET'])]
final class CashTransactionIdsApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly CashTransactionRepository $transactions,
    ) {
    }

    #[OA\Get(summary: 'Выбрать операции без переводов', tags: ['Cash'])]
    #[OA\Response(response: 200, description: 'Выбрать операции без переводов', content: new OA\JsonContent(required: ['total'], properties: [new OA\Property(property: 'total', type: 'integer'), new OA\Property(property: 'items', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'category_id', 'counterparty_id', 'project_id', 'center_id', 'split', 'unallocated'], properties: [
        new OA\Property(property: 'id', type: 'string'),
        new OA\Property(property: 'category_id', type: 'string', nullable: true), new OA\Property(property: 'counterparty_id', type: 'string', nullable: true), new OA\Property(property: 'project_id', type: 'string', nullable: true), new OA\Property(property: 'center_id', type: 'string', nullable: true),
        new OA\Property(property: 'split', type: 'boolean'), new OA\Property(property: 'unallocated', type: 'boolean')]))]))]
    #[OA\Response(response: 403, description: 'Нет права записи')]
    #[OA\Response(response: 422, description: 'Неверные данные')]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: 422)] CashTransactionListRequest $request = new CashTransactionListRequest()): JsonResponse
    {
        return $this->json($this->transactions->selection($this->companyService->getActiveCompany(), $request->filters()));
    }
}
