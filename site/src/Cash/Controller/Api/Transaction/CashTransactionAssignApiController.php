<?php

declare(strict_types=1);

namespace App\Cash\Controller\Api\Transaction;

use App\Cash\Api\Request\CashTransactionAssignRequest;
use App\Cash\Application\Transaction\AssignCashTransactionsAction;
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
#[Route('/api/cash/transactions/assign', name: 'api_cash_transaction_assign', methods: ['POST'])]
final class CashTransactionAssignApiController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $companyService,
        private readonly AssignCashTransactionsAction $action,
    ) {
    }

    #[OA\Post(summary: 'Назначить статью, контрагента или проект с ЦФО', tags: ['Cash'])]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CashTransactionAssignRequest::class)))]
    #[OA\Response(response: 200, description: 'Назначить статью, контрагента или проект с ЦФО', content: new OA\JsonContent(required: ['changed', 'previous'], properties: [new OA\Property(property: 'changed', type: 'integer'), new OA\Property(property: 'previous', type: 'array', items: new OA\Items(type: 'object', required: ['id', 'value'], properties: [new OA\Property(property: 'id', type: 'string'), new OA\Property(property: 'value', oneOf: [new OA\Schema(type: 'string', format: 'uuid', nullable: true), new OA\Schema(type: 'object', required: ['project_id', 'center_id'], properties: [new OA\Property(property: 'project_id', type: 'string', format: 'uuid'), new OA\Property(property: 'center_id', type: 'string', format: 'uuid')])])]))]))]
    #[OA\Response(response: 403, description: 'Нет права записи')]
    #[OA\Response(response: 422, description: 'Неверные данные')]
    public function __invoke(#[MapRequestPayload(validationFailedStatusCode: 422)] CashTransactionAssignRequest $request): JsonResponse
    {
        return $this->json(($this->action)($this->companyService->getActiveCompany(), $request->field, $request->items));
    }
}
