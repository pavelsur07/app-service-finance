<?php

declare(strict_types=1);

namespace App\Balance\Controller\Api\Cash;

use App\Balance\Api\Response\BalanceCashReconciliation;
use App\Balance\Application\CashReconciliationView;
use App\Balance\Security\BalanceAccess;
use App\Shared\Service\ActiveCompanyService;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
#[Route('/api/balance/cash/reconciliation', name: 'api_balance_cash_reconciliation', methods: ['GET'])]
final class GetBalanceCashReconciliationController extends AbstractController
{
    public function __construct(
        private readonly ActiveCompanyService $activeCompany,
        private readonly BalanceAccess $access,
        private readonly CashReconciliationView $reconciliation,
    ) {
    }

    #[OA\Get(summary: 'Сверка ДДС и баланса на дату без записи', tags: ['Balance'])]
    #[OA\Parameter(name: 'date', in: 'query', required: true, schema: new OA\Schema(type: 'string', format: 'date'))]
    #[OA\Response(response: 200, description: 'Сверка', content: new OA\JsonContent(ref: new Model(type: BalanceCashReconciliation::class)))]
    #[OA\Response(response: 403, description: 'Нужно право manage')]
    #[OA\Response(response: 422, description: 'balance_validation_failed — причина отказа')]
    public function __invoke(Request $request): JsonResponse
    {
        $companyId = (string) $this->activeCompany->getActiveCompany()->getId();
        $actor = $this->access->actor($companyId, 'manage');

        return $this->json($this->reconciliation->view($companyId, $request->query->getString('date')));
    }
}
