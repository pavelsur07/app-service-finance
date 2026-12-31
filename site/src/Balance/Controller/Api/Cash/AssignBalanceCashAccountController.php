<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Cash;

use App\Balance\Api\Request\BalanceCashAssignRequest;
use App\Balance\Api\Request\BalanceDocumentSaveRequest;
use App\Balance\Api\Response\BalanceCashAssigned;
use App\Balance\Application\AssignCashAccountAction;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/cash/assignments', name: 'api_balance_cash_assign', methods: ['POST'])]
final class AssignBalanceCashAccountController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly AssignCashAccountAction $assign,
    ) {
    }

    #[OA\Post(summary: 'Назначить счёт операциям группы или убрать назначение', tags: ['Balance'])]
    #[OA\Response(response: 200, description: 'Сохранено', content: new OA\JsonContent(ref: new Model(type: BalanceCashAssigned::class)))]
    #[OA\Parameter(name: 'X-CSRF-Token', in: 'header', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: BalanceCashAssignRequest::class)))]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    #[OA\Response(response: 409, description: 'balance_conflict — настройки или операции изменились')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина, у пачки правил — по ключам в fields')]
    public function __invoke(#[MapRequestPayload(serializationContext: BalanceDocumentSaveRequest::REQUIRE_ALL, validationFailedStatusCode: 422)] BalanceCashAssignRequest $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json(($this->assign)($companyId, $actor, $request));
    }
}
